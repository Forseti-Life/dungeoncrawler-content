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
   * NorthPole is a valid new-campaign start location.
   */
  public function testNorthPoleIsSelectableAndValid(): void {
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
    $this->assertStringContainsString('NorthPole', (string) $built['theme']['#options']['northpole']);
    $this->assertArrayHasKey('classic_dungeon', $built['theme']['#options']);
    $this->assertArrayNotHasKey('undead_crypt', $built['theme']['#options']);
    $state->setValue('theme', 'northpole');
    $form->validateForm($built, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame('storyline-d832b442-90ba-4921-8206-27557536286b', $state->getValue('storyline_template_id'));

    $retired = new FormState();
    $retired->setValue('theme', 'undead_crypt');
    $form->validateForm($built, $retired);
    $this->assertArrayHasKey('theme', $retired->getErrors());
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
