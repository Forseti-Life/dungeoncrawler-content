<?php

namespace Drupal\Tests\dungeoncrawler_content\Support;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;

/**
 * Builds objective services backed by the repository seed catalog.
 */
final class ObjectiveTypeTestFactory {

  private static ?CanonicalCatalogService $catalog = NULL;

  public static function catalog(): CanonicalCatalogService {
    if (self::$catalog === NULL) {
      $path = dirname(__DIR__, 3) . '/config/catalog/objective_types.json';
      $seed = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
      $entries = [];
      foreach ($seed['entries'] as $entry) {
        $entries[] = [
          'entry_key' => (string) $entry['entry_key'],
          'label' => (string) $entry['label'],
          'description' => $entry['description'] ?? NULL,
          'sort_order' => (int) $entry['sort_order'],
          'status' => (string) $entry['status'],
          'payload' => $entry['payload'],
          'published_at' => 1,
        ];
      }
      self::$catalog = new InMemoryCanonicalCatalog($entries, [
        'set_key' => (string) $seed['set_key'],
        'set_version' => '1.0.0',
        'schema_version' => (string) $seed['schema_version'],
        'label' => (string) $seed['label'],
        'description' => $seed['description'] ?? NULL,
        'source_hash' => str_repeat('0', 64),
        'published_at' => 1,
      ]);
    }
    return self::$catalog;
  }

  public static function service(): ObjectiveTypeService {
    return new ObjectiveTypeService(self::catalog());
  }

}
