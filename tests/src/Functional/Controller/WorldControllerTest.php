<?php

namespace Drupal\Tests\dungeoncrawler_content\Functional\Controller;

use Drupal\Tests\BrowserTestBase;

/**
 * Tests WorldController functionality.
 *
 * @group dungeoncrawler_content
 * @group controller
 */
class WorldControllerTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['dungeoncrawler_content'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests world page display - positive case.
   */
  public function testWorldPageDisplayPositive(): void {
    $this->drupalGet('/world');
    $this->assertSession()->statusCodeEquals(200);

    // Verify expected content structure/blocks.
    $this->assertSession()->pageTextContains('The Living Multiverse');
    $this->assertSession()->elementsCount('css', '.world-lore-card', 6);

    // Verify the vision is distinguished from existing capabilities.
    $this->assertSession()->pageTextContains('open-source virtual tabletop');
    $this->assertSession()->linkByHrefExists('https://github.com/Forseti-Life/dungeoncrawler-content');
    $this->assertSession()->pageTextContains('alternative to Foundry Virtual Tabletop');
    $this->assertSession()->pageTextContains('future we are working toward');
    $this->assertSession()->pageTextContains('Worlds Hosted by Anyone');
    $this->assertSession()->pageTextContains('A Network of Peers');
    $this->assertSession()->pageTextContains('actors, settings, storylines');
    $this->assertSession()->pageTextContains('Actors Without Borders');
    $this->assertSession()->pageTextContains('Ideas That Travel');
    $this->assertSession()->pageTextContains('Open Source, Open Possibilities');
    $this->assertSession()->pageTextContains('A Living Multiverse');
    $this->assertSession()->pageTextContains('Software comes and goes. Players come and go. Ideas are forever.');
    $this->assertSession()->elementExists('css', '.world-lore-card--shard-campaigns');
    $this->assertSession()->elementExists('css', '.world-lore-card--living-histories');

    // Verify CTA buttons.
    $this->assertSession()->linkExists('View Campaigns');
    $this->assertSession()->linkExists('View Game Flow');
  }

  /**
   * Tests world page cache headers.
   */
  public function testWorldPageCacheHeaders(): void {
    $this->drupalGet('/world');
    $this->assertSession()->statusCodeEquals(200);

    // Verify cache headers are properly configured.
    $this->assertSession()->responseHeaderExists('X-Drupal-Cache-Contexts');

    // World page should be cacheable as a public content page.
    $cache_control = $this->getSession()->getResponseHeader('Cache-Control');
    $this->assertNotNull($cache_control, 'Cache-Control header should be present');

    // Page should be publicly accessible without authentication.
    $this->assertSession()->statusCodeNotEquals(403);
  }

}
