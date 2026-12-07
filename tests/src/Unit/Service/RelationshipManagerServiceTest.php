<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

class RelationshipManagerServiceTest extends UnitTestCase {

  private function database(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query('CREATE TABLE {dungeoncrawler_content_relationships} (id INTEGER PRIMARY KEY, relationship_id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, relationship_type TEXT, attitude TEXT, status TEXT, notes TEXT, relationship_data TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_relationships} (id INTEGER PRIMARY KEY, campaign_id INTEGER, relationship_id TEXT, default_relationship_id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, relationship_type TEXT, attitude TEXT, status TEXT, relationship_state TEXT, created_at INTEGER, updated_at INTEGER)');
    return $database;
  }

  private function service(
    SqliteConnection $database
  ): RelationshipManagerService {
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn(
      $this->createMock(LoggerChannelInterface::class)
    );
    return new RelationshipManagerService(
      $database,
      $logger,
      $this->createMock(CampaignStateService::class)
    );
  }

  public function testEagerCopyRemainsReadableWithoutCanonicalRow(): void {
    $database = $this->database();
    $database->insert('dungeoncrawler_content_relationships')->fields([
      'id' => 1,
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'friendly',
      'status' => 'known',
      'notes' => 'Canonical edge.',
      'relationship_data' => '{"storyline_id":"demo"}',
      'created' => 1,
      'updated' => 2,
    ])->execute();
    $service = $this->service($database);
    $this->assertSame(1, $service->seedLibraryRelationships(42));
    $database->delete('dungeoncrawler_content_relationships')->execute();

    $rows = $service->listEntityRelationships(
      42,
      'campaign_npc',
      'npc_guide'
    );

    $this->assertCount(1, $rows);
    $this->assertSame('guide-knows-scout', $rows[0]['relationship_id']);
    $this->assertSame(42, (int) $rows[0]['campaign_id']);
    $this->assertSame(
      'demo',
      $rows[0]['relationship_state']['storyline_id']
    );
    $this->assertSame(
      1,
      (int) $database->select('dc_campaign_relationships')
        ->countQuery()
        ->execute()
        ->fetchField()
    );
  }

  public function testRuntimeChangeCreatesOnlyOneCampaignOverride(): void {
    $database = $this->database();
    $database->insert('dungeoncrawler_content_relationships')->fields([
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'friendly',
      'status' => 'known',
      'relationship_data' => '{"trust":2}',
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $service = $this->service($database);

    $inserted = $service->upsertRuntimeRelationship(42, [
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'hostile',
      'status' => 'known',
      'relationship_state' => ['trust' => 1],
    ]);
    $rows = $service->listEntityRelationships(
      42,
      'campaign_npc',
      'npc_guide'
    );

    $this->assertSame(1, $inserted);
    $this->assertCount(1, $rows);
    $this->assertSame('hostile', $rows[0]['attitude']);
    $this->assertSame(1, $rows[0]['relationship_state']['trust']);
    $this->assertSame(
      1,
      (int) $database->select('dc_campaign_relationships')
        ->countQuery()
        ->execute()
        ->fetchField()
    );
  }

  public function testCampaignRelationshipRemainsEditableAfterMatchingCanonical(): void {
    $database = $this->database();
    $database->insert('dungeoncrawler_content_relationships')->fields([
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'friendly',
      'status' => 'known',
      'relationship_data' => '{"trust":2}',
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $service = $this->service($database);
    $edge = [
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'hostile',
      'status' => 'known',
      'relationship_state' => ['trust' => 1],
    ];
    $service->upsertRuntimeRelationship(42, $edge);

    $service->upsertRuntimeRelationship(42, array_replace($edge, [
      'attitude' => 'friendly',
      'relationship_state' => ['trust' => 2],
    ]));

    $this->assertSame(
      1,
      (int) $database->select('dc_campaign_relationships')
        ->countQuery()
        ->execute()
        ->fetchField()
    );
    $row = $database->select('dc_campaign_relationships', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame('friendly', $row['attitude']);
    $this->assertSame(['trust' => 2], json_decode($row['relationship_state'], TRUE, 512, JSON_THROW_ON_ERROR));
  }

  public function testStorylineContactReadDoesNotReseedDeletedCampaignRelationship(): void {
    $database = $this->database();
    $service = $this->service($database);
    $database->insert('dungeoncrawler_content_relationships')->fields([
      'relationship_id' => 'guide-knows-scout',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_tavern_keeper',
      'target_type' => 'storyline',
      'target_id' => 'story',
      'relationship_type' => 'broker',
      'attitude' => 'friendly',
      'status' => 'known',
      'relationship_data' => '{}',
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $service->refreshCampaignStorylineContacts(42);
    $this->assertSame(
      0,
      (int) $database->select('dc_campaign_relationships')->countQuery()->execute()->fetchField()
    );
  }

}
