<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignStorylineStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests independent revisions of campaign storyline instances.
 *
 * @group dungeoncrawler_content
 */
final class CampaignStorylineStorageTest extends UnitTestCase {

  /**
   * Installing revisions preserves existing source versions and runtime state.
   */
  public function testRevisionUpdatePreservesExistingInstances(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_version TEXT, status TEXT)');
    $database->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'story',
      'template_version' => '2.1.0',
      'status' => 'active',
    ])->execute();
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $database);
    \Drupal::setContainer($container);
    try {
      dungeoncrawler_content_update_10259();
      $row = $database->select('dc_campaign_storylines', 's')->fields('s')->execute()->fetchAssoc();
      $this->assertSame(1, (int) $row['revision']);
      $this->assertSame('2.1.0', $row['template_version']);
      $this->assertSame('active', $row['status']);
      $database->update('dc_campaign_storylines')->fields(['revision' => 3])->execute();
      dungeoncrawler_content_update_10259();
      $this->assertSame(3, (int) $database->query('SELECT revision FROM {dc_campaign_storylines}')->fetchField());
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  /**
   * Runtime changes advance only the selected instance, not its source version.
   */
  public function testRuntimeRevisionsAreIndependentFromSourceVersions(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_version TEXT, status TEXT, updated_at INTEGER, revision INTEGER, PRIMARY KEY(campaign_id, storyline_id))');
    $storage = new CampaignStorylineStorage($database);
    foreach ([1, 2] as $campaign) {
      $storage->insert([
        'campaign_id' => $campaign,
        'storyline_id' => 'story',
        'template_version' => '2.1.0',
        'status' => 'available',
        'updated_at' => 1,
      ]);
    }
    $active = $storage->update(1, 'story', ['status' => 'active', 'updated_at' => 2]);
    $this->assertSame(2, $active['revision']);
    $unchanged = $storage->update(1, 'story', ['status' => 'active', 'updated_at' => 3]);
    $this->assertSame(2, (int) $unchanged['revision']);
    $this->assertSame(2, (int) $unchanged['updated_at']);
    $completed = $storage->update(1, 'story', ['status' => 'completed', 'updated_at' => 4]);
    $this->assertSame(3, $completed['revision']);
    $this->assertSame('2.1.0', $completed['template_version']);
    $other = $database->select('dc_campaign_storylines', 's')->fields('s')
      ->condition('campaign_id', 2)->execute()->fetchAssoc();
    $this->assertSame(1, (int) $other['revision']);
    $this->assertSame('available', $other['status']);
    $this->expectException(\OutOfBoundsException::class);
    $storage->update(3, 'story', ['status' => 'active']);
  }

}
