<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class CampaignActorIdentityResolverTest extends UnitTestCase {

  public function testTavernKeeperUsesOneCanonicalSourceIdentity(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, state_data TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 41,
      'campaign_id' => 7,
      'instance_id' => 'placed-eldric',
      'state_data' => '{"source_canonical_actor_id":"tavern_keeper","content_id":"tavern_keeper"}',
    ])->execute();
    $resolver = new CampaignActorIdentityResolver($db);
    $this->assertSame(41, (int) $resolver->findBySource(7, 'tavern_keeper')['id']);
    $this->assertNull($resolver->findBySource(7, 'npc_tavern_keeper'));
  }

}
