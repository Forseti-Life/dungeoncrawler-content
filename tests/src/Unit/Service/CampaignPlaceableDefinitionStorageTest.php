<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignPlaceableDefinitionStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group campaign_objects
 */
final class CampaignPlaceableDefinitionStorageTest extends UnitTestCase {

  public function testExistingCampaignDefinitionWinsLaterCanonicalChanges(): void {
    $db = $this->database();
    $storage = new CampaignPlaceableDefinitionStorage($db);
    foreach (['obstacle' => 'obstacle_object', 'trap' => 'trap', 'hazard' => 'hazard'] as $family => $content_type) {
      $db->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => $content_type,
        'content_id' => $family,
        'version' => '1.0.0',
        'name' => 'Canonical ' . $family,
        'schema_data' => json_encode(['category' => $family], JSON_THROW_ON_ERROR),
      ])->execute();
      $first = $storage->ensurePublished(7, $family, $family);
      $db->update('dungeoncrawler_content_registry')
        ->fields(['version' => '2.0.0', 'name' => 'Changed', 'schema_data' => '{"category":"changed"}'])
        ->condition('content_type', $content_type)
        ->condition('content_id', $family)
        ->execute();
      $second = $storage->ensurePublished(7, $family, $family);
      $this->assertSame($first, $second);
      $this->assertSame('Canonical ' . $family, $second['name']);
    }
    $this->assertSame(3, (int) $db->select('dc_campaign_content_registry', 'r')->countQuery()->execute()->fetchField());
  }

  private function database(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    return $db;
  }

}
