<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Form\CampaignCreateForm;
use Drupal\dungeoncrawler_content\Service\CampaignClockService;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CampaignNameGeneratorService;
use Drupal\dungeoncrawler_content\Service\SchemaLoader;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the campaign start-location selector.
 *
 * @group dungeoncrawler_content
 */
class CampaignCreateFormTest extends UnitTestCase {

  /**
   * NorthPole is not a new-campaign start location.
   */
  public function testNorthPoleIsNotSelectableOrValid(): void {
    $stories = $this->createMock(StorylineManagerService::class);
    $stories->method('listTemplates')->willReturn([
      ['template_id' => 'storyline', 'name' => 'Pickup Rocks'],
    ]);
    $stories->method('getTemplate')->willReturn(['name' => 'NorthPole']);
    $stories->method('isTemplateArchived')->willReturn(FALSE);
    $names = $this->createMock(CampaignNameGeneratorService::class);
    $names->method('generate')->willReturn('New Campaign');
    $initializer = $this->createMock(CampaignInitializationService::class);
    $schemas = $this->createMock(SchemaLoader::class);
    $schemas->method('validateCampaignData')->willReturn(['valid' => TRUE, 'errors' => []]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $form = new CampaignCreateForm(
      $this->createMock(Connection::class),
      $this->createMock(UuidInterface::class),
      $time,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $schemas,
      $initializer,
      $names,
      $stories,
    );
    $form->setStringTranslation($this->getStringTranslationStub());
    $state = new FormState();
    $built = $form->buildForm([], $state);
    $this->assertSame('pickup_rocks', $built['theme']['#default_value']);
    $this->assertArrayNotHasKey('northpole', $built['theme']['#options']);
    $this->assertArrayNotHasKey('classic_dungeon', $built['theme']['#options']);
    $this->assertArrayNotHasKey('introduction-to-game-mechanics', $built['theme']['#options']);
    $this->assertArrayHasKey('pickup_rocks', $built['theme']['#options']);
    $this->assertArrayNotHasKey('undead_crypt', $built['theme']['#options']);
    $state->setValue('theme', 'northpole');
    $form->validateForm($built, $state);
    $this->assertArrayHasKey('theme', $state->getErrors());

    $classic = new FormState();
    $classic->setValue('theme', 'classic_dungeon');
    $form->validateForm($built, $classic);
    $this->assertArrayHasKey('theme', $classic->getErrors());

    $retired = new FormState();
    $retired->setValue('theme', 'undead_crypt');
    $form->validateForm($built, $retired);
    $this->assertArrayHasKey('theme', $retired->getErrors());
  }

  /**
   * Pickup Rocks is a valid new-campaign start location.
   */
  public function testPickupRocksIsSelectableAndValid(): void {
    $stories = $this->createMock(StorylineManagerService::class);
    $stories->method('listTemplates')->willReturn([
      ['template_id' => 'storyline', 'name' => 'Pickup Rocks'],
    ]);
    $stories->method('getTemplate')->willReturnCallback(
      static fn(string $template_id): array => ['name' => $template_id === 'storyline' ? 'Pickup Rocks' : 'Template'],
    );
    $stories->method('isTemplateArchived')->willReturn(FALSE);
    $names = $this->createMock(CampaignNameGeneratorService::class);
    $names->method('generate')->willReturn('New Campaign');
    $schemas = $this->createMock(SchemaLoader::class);
    $schemas->method('validateCampaignData')->willReturn(['valid' => TRUE, 'errors' => []]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $form = new CampaignCreateForm(
      $this->createMock(Connection::class),
      $this->createMock(UuidInterface::class),
      $time,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $schemas,
      $this->createMock(CampaignInitializationService::class),
      $names,
      $stories,
    );
    $form->setStringTranslation($this->getStringTranslationStub());
    $state = new FormState();
    $state->setValue('theme', 'pickup_rocks');
    $built = $form->buildForm([], $state);
    $this->assertArrayHasKey('pickup_rocks', $built['theme']['#options']);
    $this->assertStringContainsString('Pickup Rocks', (string) $built['theme']['#options']['pickup_rocks']);
    $this->assertSame('storyline', $built['storyline_template_id']['#value']);

    $form->validateForm($built, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame('storyline', $state->getValue('storyline_template_id'));
  }

  public function testForestStorylineLaunchesThroughGeneratedCampaignSource(): void {
    $launch_source = [
      'kind' => 'forest_cave',
      'world_id' => 'Forseti',
      'district_h3' => '8a2a134d4497fff',
      'seed' => 'forest-frontier',
      'party_level' => 1,
      'population_rule' => 'party_level_1_5_seeded_0_75_to_5',
      'vertical_rule' => 'paired_below',
    ];
    $template = [
      'template_id' => 'forest-frontier',
      'name' => 'Forest Frontier',
      'template_data' => [
        'template_id' => 'forest-frontier',
        'name' => 'Forest Frontier',
        'metadata' => [
          'generated_outline' => [
            'entry_point' => ['primary_district_id' => 'existing-forest-district'],
          ],
          'launch_source' => $launch_source,
        ],
      ],
    ];
    $stories = $this->createMock(StorylineManagerService::class);
    $stories->method('listTemplates')->willReturn([$template]);
    $stories->method('getTemplate')->willReturn($template);
    $stories->method('isTemplateArchived')->willReturn(FALSE);
    $form = new CampaignCreateForm(
      $this->createMock(Connection::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $this->createMock(SchemaLoader::class),
      $this->createMock(CampaignInitializationService::class),
      $this->createMock(CampaignNameGeneratorService::class),
      $stories,
    );
    $method = new \ReflectionMethod($form, 'campaignSourceForTheme');
    $source = $method->invoke($form, 'forest-frontier');

    $this->assertSame($launch_source + [
      'storyline_template_id' => 'forest-frontier',
    ], $source);
  }

  /**
   * Archived Pickup Rocks storyline is not offered.
   */
  public function testArchivedPickupRocksIsNotSelectable(): void {
    $stories = $this->createMock(StorylineManagerService::class);
    $stories->method('listTemplates')->willReturn([
      [
        'template_id' => 'storyline',
        'name' => 'Pickup Rocks',
        'template_data' => ['_archive_meta' => ['archived' => TRUE]],
      ],
    ]);
    $stories->method('getTemplate')->willReturn(['name' => 'Pickup Rocks']);
    $stories->method('isTemplateArchived')->willReturn(TRUE);
    $names = $this->createMock(CampaignNameGeneratorService::class);
    $names->method('generate')->willReturn('New Campaign');
    $schemas = $this->createMock(SchemaLoader::class);
    $schemas->method('validateCampaignData')->willReturn(['valid' => TRUE, 'errors' => []]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $form = new CampaignCreateForm(
      $this->createMock(Connection::class),
      $this->createMock(UuidInterface::class),
      $time,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $schemas,
      $this->createMock(CampaignInitializationService::class),
      $names,
      $stories,
    );
    $form->setStringTranslation($this->getStringTranslationStub());
    $built = $form->buildForm([], new FormState());
    $this->assertArrayNotHasKey('pickup_rocks', $built['theme']['#options']);
  }

  /**
   * All published storylines are listed with filter markup and unpublished entries disabled.
   */
  public function testAllStorylinesAreListedFilterableAndGuardUnpublishedEntries(): void {
    $stories = $this->createMock(StorylineManagerService::class);
    $stories->method('listTemplates')->willReturn([
      [
        'template_id' => 'storyline',
        'name' => 'Pickup Rocks',
        'template_data' => ['metadata' => ['generated_outline' => ['entry_point' => ['primary_district_id' => 'district-published']]]],
      ],
      [
        'template_id' => 'the-clans-blight',
        'name' => "The Clan's Blight",
        'template_data' => ['metadata' => ['generated_outline' => ['entry_point' => ['primary_district_id' => 'district-unpublished']]]],
      ],
      [
        'template_id' => 'archived-story',
        'name' => 'Archived Story',
        'template_data' => ['_archive_meta' => ['archived' => TRUE]],
      ],
    ]);
    $stories->method('isTemplateArchived')->willReturnCallback(
      static fn(array $template): bool => (bool) ($template['template_data']['_archive_meta']['archived'] ?? FALSE)
    );

    $connection = $this->createMock(Connection::class);
    $connection->method('select')->willReturnCallback(function (): SelectInterface {
      $dungeon_id = '';
      $select = $this->createMock(SelectInterface::class);
      $select->method('fields')->willReturnSelf();
      $select->method('range')->willReturnSelf();
      $select->method('condition')->willReturnCallback(
        static function ($field, $value) use (&$dungeon_id, $select): SelectInterface {
          $dungeon_id = (string) $value;
          return $select;
        }
      );
      $select->method('execute')->willReturnCallback(function () use (&$dungeon_id): StatementInterface {
        $statement = $this->createMock(StatementInterface::class);
        $published_version_id = $dungeon_id === 'district-published' ? 'version-1' : NULL;
        $statement->method('fetchAll')->willReturn([
          ['dungeon_id' => $dungeon_id, 'published_version_id' => $published_version_id],
        ]);
        return $statement;
      });
      return $select;
    });

    $names = $this->createMock(CampaignNameGeneratorService::class);
    $names->method('generate')->willReturn('New Campaign');
    $schemas = $this->createMock(SchemaLoader::class);
    $schemas->method('validateCampaignData')->willReturn(['valid' => TRUE, 'errors' => []]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $form = new CampaignCreateForm(
      $connection,
      $this->createMock(UuidInterface::class),
      $time,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $schemas,
      $this->createMock(CampaignInitializationService::class),
      $names,
      $stories,
    );
    $form->setStringTranslation($this->getStringTranslationStub());

    $built = $form->buildForm([], new FormState());

    $this->assertContains('dc-storyline-form', $built['#attributes']['class']);
    $this->assertArrayHasKey('data-dc-storyline-filter-form', $built['#attributes']);
    $this->assertSame('search', $built['storyline_filter']['#type']);
    $this->assertArrayHasKey('data-dc-storyline-filter-input', $built['storyline_filter']['#attributes']);
    $this->assertArrayHasKey('data-dc-storyline-filter-empty', $built['storyline_filter_empty']['#attributes']);

    $this->assertSame('pickup_rocks', $built['theme']['#default_value']);
    $this->assertArrayNotHasKey('classic_dungeon', $built['theme']['#options']);
    $this->assertArrayNotHasKey('introduction-to-game-mechanics', $built['theme']['#options']);
    $this->assertArrayHasKey('pickup_rocks', $built['theme']['#options']);
    $this->assertArrayHasKey('the-clans-blight', $built['theme']['#options']);
    $this->assertArrayNotHasKey('archived-story', $built['theme']['#options']);

    $this->assertFalse($built['theme']['pickup_rocks']['#disabled']);
    $this->assertSame('pickup rocks', $built['theme']['pickup_rocks']['#wrapper_attributes']['data-dc-storyline-name']);
    $this->assertSame('', $built['theme']['pickup_rocks']['#wrapper_attributes']['data-dc-storyline-option']);
    $this->assertTrue($built['theme']['the-clans-blight']['#disabled']);
    $this->assertStringContainsString(
      'entry location not published yet',
      (string) $built['theme']['#options']['the-clans-blight']
    );
    $this->assertSame('the clan\'s blight', $built['theme']['the-clans-blight']['#wrapper_attributes']['data-dc-storyline-name']);

    $state = new FormState();
    $state->setValue('theme', 'the-clans-blight');
    $form->validateForm($built, $state);
    $this->assertArrayHasKey('theme', $state->getErrors());
  }

  public function testGeneratedForestCampaignIsNotSelectable(): void {
    $schemas = $this->createMock(SchemaLoader::class);
    $schemas->method('validateCampaignData')->willReturn(['valid' => TRUE, 'errors' => []]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $form = new CampaignCreateForm(
      $this->createMock(Connection::class),
      $this->createMock(UuidInterface::class),
      $time,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CampaignClockService::class),
      $schemas,
      $this->createMock(CampaignInitializationService::class),
      $this->createMock(CampaignNameGeneratorService::class),
      $this->createMock(StorylineManagerService::class),
    );
    $form->setStringTranslation($this->getStringTranslationStub());
    $state = new FormState();
    $state->setValue('theme', 'forest_cave');
    $built = $form->buildForm([], $state);
    $this->assertArrayNotHasKey('forest_cave', $built['theme']['#options']);
    $this->assertArrayNotHasKey('forest_world_id', $built);
    $this->assertArrayNotHasKey('forest_district_h3', $built);
    $this->assertArrayNotHasKey('forest_seed', $built);
    $this->assertArrayNotHasKey('forest_party_level', $built);
    $form->validateForm($built, $state);
    $this->assertArrayHasKey('theme', $state->getErrors());
  }

}
