<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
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
    $this->assertSame('classic_dungeon', $built['theme']['#default_value']);
    $this->assertArrayNotHasKey('northpole', $built['theme']['#options']);
    $this->assertArrayHasKey('classic_dungeon', $built['theme']['#options']);
    $this->assertArrayHasKey('pickup_rocks', $built['theme']['#options']);
    $this->assertArrayNotHasKey('undead_crypt', $built['theme']['#options']);
    $state->setValue('theme', 'northpole');
    $form->validateForm($built, $state);
    $this->assertArrayHasKey('theme', $state->getErrors());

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

  /**
   * Archived Pickup Rocks storyline is not offered.
   */
  public function testArchivedPickupRocksIsNotSelectable(): void {
    $stories = $this->createMock(StorylineManagerService::class);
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
