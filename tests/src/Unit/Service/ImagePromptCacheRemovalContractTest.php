<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
class ImagePromptCacheRemovalContractTest extends TestCase {

  public function testVertexProviderDoesNotReadOrWritePromptCache(): void {
    $source = (string) file_get_contents(
      dirname(__DIR__, 4)
        . '/src/Service/VertexImageGenerationService.php'
    );
    $this->assertStringNotContainsString(
      'dungeoncrawler_content_image_prompt_cache',
      $source
    );
    $this->assertStringNotContainsString('loadCachedResult', $source);
    $this->assertStringNotContainsString('storeCacheEntry', $source);
  }

  public function testContentSeederDoesNotRepopulatePromptCache(): void {
    $source = (string) file_get_contents(
      dirname(__DIR__, 4)
        . '/src/Service/ContentSeederService.php'
    );
    $this->assertStringNotContainsString(
      "insert('dungeoncrawler_content_image_prompt_cache')",
      $source
    );
  }

}
