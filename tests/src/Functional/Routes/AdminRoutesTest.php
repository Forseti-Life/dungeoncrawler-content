<?php

namespace Drupal\Tests\dungeoncrawler_content\Functional\Routes;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\dungeoncrawler_content\Functional\Traits\TestDataBuilderTrait;

/**
 * Tests admin routes in the dungeon crawler module.
 *
 * @group dungeoncrawler_content
 * @group routes
 */
class AdminRoutesTest extends BrowserTestBase {

  use TestDataBuilderTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['dungeoncrawler_content'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests settings route - positive case.
   */
  public function testSettingsRoutePositive(): void {
    $user = $this->createTestUser(['administer site configuration']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler/settings');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Dungeon Crawler Settings');
  }

  /**
   * Tests settings route - negative case (no permission).
   */
  public function testSettingsRouteNegative(): void {
    // Try to access without permission
    $this->drupalGet('/admin/config/content/dungeoncrawler/settings');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests dashboard route - positive case.
   */
  public function testDashboardRoutePositive(): void {
    $user = $this->createTestUser(['access content overview']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Game Content Dashboard');
  }

  /**
   * Tests generated image browser route - positive case.
   */
  public function testGeneratedImageBrowserRoutePositive(): void {
    $user = $this->createTestUser(['access content overview']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/content/dungeoncrawler/generated-images');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Generated Images');
    $this->assertSession()->pageTextContains('Generated Image Browser');
  }

  /**
   * Tests room turn log browser route - positive case.
   */
  public function testRoomTurnLogBrowserRoutePositive(): void {
    $user = $this->createTestUser(['access content overview']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/content/dungeoncrawler/room-turn-logs');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Room Turn Logs');
  }

  /**
   * Tests text-to-speech smoke route without the external provider module.
   */
  public function testTextToSpeechRoutePositiveWithoutProvider(): void {
    $user = $this->createTestUser(['administer site configuration']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler/text-to-speech');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Text-to-Speech');
    $this->assertSession()->pageTextContains('The Forseti TTS module is not installed or enabled in this Drupal site.');
  }

  /**
   * Tests dashboard route - negative case (no permission).
   */
  public function testDashboardRouteNegative(): void {
    // Try to access without permission
    $this->drupalGet('/admin/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests dashboard route - negative case (anonymous user).
   */
  public function testDashboardRouteNegativeAnonymous(): void {
    $this->drupalGet('/admin/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests generated image browser route - negative case (anonymous user).
   */
  public function testGeneratedImageBrowserRouteNegativeAnonymous(): void {
    $this->drupalGet('/admin/content/dungeoncrawler/generated-images');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests room turn log browser route - negative case (anonymous user).
   */
  public function testRoomTurnLogBrowserRouteNegativeAnonymous(): void {
    $this->drupalGet('/admin/content/dungeoncrawler/room-turn-logs');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests settings route - negative case (user with insufficient permissions).
   */
  public function testSettingsRouteInsufficientPermissions(): void {
    $user = $this->drupalCreateUser(['access content overview']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler/settings');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests dashboard route - negative case (user with wrong permission).
   */
  public function testDashboardRouteWrongPermission(): void {
    $user = $this->drupalCreateUser(['administer site configuration']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests settings route - negative case (anonymous user).
   */
  public function testSettingsRouteAnonymous(): void {
    $this->drupalGet('/admin/config/content/dungeoncrawler/settings');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests the configuration overview page for a site administrator.
   */
  public function testAdminOverviewPositive(): void {
    $user = $this->createTestUser(['administer site configuration']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Dungeon Crawler Content configuration');
    $this->assertSession()->pageTextContains('Required');
    $this->assertSession()->pageTextContains('Optional');

    $page = $this->getSession()->getPage();
    $sections = $page->findAll('css', 'details.dc-admin-details');
    $this->assertCount(5, $sections);
    foreach ($sections as $section) {
      $this->assertFalse($section->hasAttribute('open'), 'Overview details must be collapsed by default.');
    }
    foreach ([
      'llm-integration-section',
      'image-generation-section',
      'tts-integration-section',
      'agent-harness-section',
      'general-settings-section',
    ] as $id) {
      $this->assertNotNull($page->find('css', '#' . $id));
    }
    $html = $page->getContent();
    $this->assertStringContainsString('/admin/config/ai-conversation/settings', $html);
    $this->assertStringContainsString('/admin/config/content/dungeoncrawler/settings', $html);
  }

  /**
   * Tests the configuration overview page requires access.
   */
  public function testAdminOverviewAccessDenied(): void {
    $this->drupalGet('/admin/config/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(403);

    $user = $this->createTestUser(['access content overview']);
    $this->drupalLogin($user);
    $this->drupalGet('/admin/config/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests the module-specific administration permission grants overview access.
   */
  public function testAdminOverviewModulePermission(): void {
    $user = $this->createTestUser(['administer dungeoncrawler content']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler');
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests the settings form renders collapsible sections closed by default.
   */
  public function testSettingsFormCollapsibleSections(): void {
    $user = $this->createTestUser(['administer site configuration']);
    $this->drupalLogin($user);

    $this->drupalGet('/admin/config/content/dungeoncrawler/settings');
    $this->assertSession()->statusCodeEquals(200);
    $page = $this->getSession()->getPage();
    foreach ([
      'llm-integration',
      'llm-game-features',
      'image-generation',
      'image-generation-gemini',
      'image-generation-vertex',
      'tts-integration',
      'agent-harness',
      'dungeon-settings',
      'display-settings',
      'discord-settings',
    ] as $id) {
      $element = $page->find('css', 'details#' . $id);
      $this->assertNotNull($element, 'Missing details section: ' . $id);
      $this->assertFalse($element->hasAttribute('open'), 'Form details must be collapsed by default: ' . $id);
    }
  }

}
