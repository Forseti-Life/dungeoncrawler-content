<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignDeletionService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class CampaignDeletionServiceTest extends UnitTestCase {

  public function testDeletesEveryCampaignScopedTableAndHonorsExclusion(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, value TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, value TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (campaign_id INTEGER, value TEXT)');
    $db->query('CREATE TABLE {combat_encounters} (id INTEGER PRIMARY KEY, campaign_id INTEGER)');
    $db->query('CREATE TABLE {combat_participants} (encounter_id INTEGER, value TEXT)');
    $db->query('CREATE TABLE {dc_actor_received_information} (campaign_id INTEGER, value TEXT)');
    $db->query('CREATE TABLE {canonical_rows} (value TEXT)');
    foreach (['dc_campaign_content_registry', 'dc_campaign_quests', 'dc_campaign_characters'] as $table) {
      $db->insert($table)->fields(['campaign_id' => 9, 'value' => 'delete'])->execute();
      $db->insert($table)->fields(['campaign_id' => 10, 'value' => 'keep'])->execute();
    }
    $db->insert('combat_encounters')->fields(['id' => 90, 'campaign_id' => 9])->execute();
    $db->insert('combat_encounters')->fields(['id' => 100, 'campaign_id' => 10])->execute();
    $db->insert('combat_participants')->fields(['encounter_id' => 90, 'value' => 'delete'])->execute();
    $db->insert('combat_participants')->fields(['encounter_id' => 100, 'value' => 'keep'])->execute();
    $db->insert('dc_actor_received_information')->fields(['campaign_id' => 9, 'value' => 'delete'])->execute();
    $service = new CampaignDeletionService($db);
    $tables = (new \ReflectionMethod($service, 'campaignScopedTables'))->invoke($service, ['dc_campaign_characters']);
    $this->assertSame([
      'combat_encounters',
      'dc_actor_received_information',
      'dc_campaign_content_registry',
      'dc_campaign_quests',
    ], $tables);
    $this->assertSame(4, $service->deleteCampaignRows(9, ['dc_campaign_characters']));
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_content_registry} WHERE campaign_id = 9')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quests} WHERE campaign_id = 9')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 9')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {combat_participants} WHERE encounter_id = 90')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {combat_participants} WHERE encounter_id = 100')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_received_information} WHERE campaign_id = 9')->fetchField());
  }

}
