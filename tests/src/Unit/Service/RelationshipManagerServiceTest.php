<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

class RelationshipManagerServiceTest extends UnitTestCase {

  /**
   * Verifies additive relationship seeding and transactional rollback.
   */
  public function testAttachmentAddsAuthoredRelationshipAttributesWithoutChangingGameplayState(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_relationships} (id INTEGER PRIMARY KEY)');
    $database->query('CREATE TABLE {dc_campaign_relationships} (id INTEGER PRIMARY KEY, campaign_id INTEGER, relationship_id TEXT, default_relationship_id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, relationship_type TEXT, attitude TEXT, status TEXT, relationship_state TEXT, created_at INTEGER, updated_at INTEGER)');
    $database->insert('dc_campaign_relationships')->fields([
      'id' => 1,
      'campaign_id' => 42,
      'relationship_id' => 'existing-edge',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'hostile',
      'status' => 'estranged',
      'relationship_state' => '{"notes":"Campaign note","trust":2}',
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new RelationshipManagerService($database, $logger, $this->createMock(CampaignStateService::class));
    $storyline = [
      'storyline_id' => 'river-story',
      'storyline_data' => [
        'contacts' => [
          [
            'entity_type' => 'campaign_npc',
            'entity_id' => 'guide',
            'runtime_entity_id' => 'npc_guide',
            'introduces_to' => [
              [
                'entity_type' => 'campaign_npc',
                'entity_id' => 'scout',
                'runtime_entity_id' => 'npc_scout',
                'relationship_type' => 'knows',
                'attitude' => 'friendly',
                'notes' => 'Storyline note',
                'relationship_state' => ['authored_in' => 'storyline_actor_relationships', 'bond' => 'former allies'],
              ],
              [
                'entity_type' => 'campaign_npc',
                'entity_id' => 'guard',
                'runtime_entity_id' => 'npc_guard',
                'relationship_type' => 'knows',
                'attitude' => 'friendly',
                'relationship_state' => ['authored_in' => 'storyline_actor_relationships', 'bond' => ''],
              ],
            ],
          ],
        ],
      ],
    ];

    $transaction = $database->startTransaction();
    $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'plan']);
    $transaction->rollBack();
    unset($transaction);
    $original = $database->select('dc_campaign_relationships', 'r')->fields('r')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame('{"notes":"Campaign note","trust":2}', $original['relationship_state']);
    $this->assertSame(1, (int) $database->select('dc_campaign_relationships', 'r')->countQuery()->execute()->fetchField());

    $transaction = $database->startTransaction();
    $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'plan']);
    unset($transaction);
    $saved = $database->select('dc_campaign_relationships', 'r')->fields('r')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame(['notes' => 'Campaign note', 'trust' => 2, 'bond' => 'former allies'], json_decode($saved['relationship_state'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame('hostile', $saved['attitude']);
    $this->assertSame('estranged', $saved['status']);
    $this->assertSame('existing-edge', $saved['relationship_id']);
    $this->assertGreaterThan(1, (int) $saved['updated_at']);
    $created = $database->select('dc_campaign_relationships', 'r')->fields('r')
      ->condition('source_id', 'npc_guide')->condition('target_id', 'npc_guard')->execute()->fetchAssoc();
    $this->assertSame('friendly', $created['attitude']);
    $created_state = json_decode($created['relationship_state'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('bond', $created_state);
    $this->assertArrayNotHasKey('notes', $created_state);

    $database->update('dc_campaign_relationships')->fields(['updated_at' => 42])->condition('id', 1)->execute();
    $transaction = $database->startTransaction();
    $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'plan']);
    unset($transaction);
    $updated_at = $database->select('dc_campaign_relationships', 'r')
      ->fields('r', ['updated_at'])->condition('id', 1)->execute()->fetchField();
    $this->assertSame(42, (int) $updated_at);

    $storyline['storyline_id'] = 'river-followup';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['relationship_state']['bond'] = 'colleagues';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['notes'] = 'Met at the ford';
    $transaction = $database->startTransaction();
    $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'next-plan']);
    unset($transaction);
    $updated = $database->select('dc_campaign_relationships', 'r')->fields('r')
      ->condition('id', $created['id'])->execute()->fetchAssoc();
    $updated_state = json_decode($updated['relationship_state'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('colleagues', $updated_state['bond']);
    $this->assertSame('Met at the ford', $updated_state['notes']);
    $this->assertSame('friendly', $updated['attitude']);

    $storyline['storyline_id'] = 'bootstrap';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['entity_id'] = 'bridge';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['runtime_entity_id'] = 'npc_bridge';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['relationship_state']['bond'] = '';
    $storyline['storyline_data']['contacts'][0]['introduces_to'][1]['notes'] = '';
    $service->seedStorylineContacts(42, $storyline);
    $bootstrapped = $database->select('dc_campaign_relationships', 'r')->fields('r')
      ->condition('source_id', 'npc_guide')->condition('target_id', 'npc_bridge')->execute()->fetchAssoc();
    $bootstrapped_state = json_decode($bootstrapped['relationship_state'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('bond', $bootstrapped_state);
    $this->assertArrayNotHasKey('notes', $bootstrapped_state);
  }

  /**
   * Rejects attachment seeding outside its transaction.
   */
  public function testAttachmentRelationshipSeedingRequiresTransaction(): void {
    $database = $this->createMock(Connection::class);
    $database->method('inTransaction')->willReturn(FALSE);
    $database->expects($this->never())->method('select');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new RelationshipManagerService($database, $logger, $this->createMock(CampaignStateService::class));

    $this->expectException(\LogicException::class);
    $service->seedStorylineContacts(42, [], ['attachment_plan_id' => 'plan']);
  }

  public function testAttachmentRelationshipSeedingRequiresStorage(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new RelationshipManagerService($database, $logger, $this->createMock(CampaignStateService::class));
    $this->assertSame([], $service->seedStorylineContacts(42, []));
    $transaction = $database->startTransaction();
    try {
      $service->seedStorylineContacts(42, [], ['attachment_plan_id' => 'plan']);
      $this->fail('Attachment cannot succeed without relationship storage.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Storyline attachment relationship storage is not installed.', $exception->getMessage());
    }
    $transaction->rollBack();
  }

  public function testAttachmentRejectsAmbiguousExistingRelationship(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_relationships} (id INTEGER PRIMARY KEY)');
    $database->query('CREATE TABLE {dc_campaign_relationships} (id INTEGER PRIMARY KEY, campaign_id INTEGER, relationship_id TEXT, default_relationship_id TEXT, source_type TEXT, source_id TEXT, target_type TEXT, target_id TEXT, relationship_type TEXT, attitude TEXT, status TEXT, relationship_state TEXT, created_at INTEGER, updated_at INTEGER)');
    foreach (['edge-one', 'edge-two'] as $id) {
      $database->insert('dc_campaign_relationships')->fields([
        'campaign_id' => 42, 'relationship_id' => $id,
        'source_type' => 'campaign_npc', 'source_id' => 'npc_guide',
        'target_type' => 'campaign_npc', 'target_id' => 'npc_scout',
        'relationship_type' => 'knows', 'relationship_state' => '{"trust":2}',
      ])->execute();
    }
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new RelationshipManagerService($database, $logger, $this->createMock(CampaignStateService::class));
    $storyline = ['storyline_id' => 'story', 'storyline_data' => ['contacts' => [[
      'entity_type' => 'campaign_npc', 'entity_id' => 'guide', 'runtime_entity_id' => 'npc_guide',
      'introduces_to' => [[
        'entity_type' => 'campaign_npc', 'entity_id' => 'scout', 'runtime_entity_id' => 'npc_scout',
        'relationship_state' => ['authored_in' => 'storyline_actor_relationships', 'bond' => 'ally'],
      ]],
    ]]]];
    $transaction = $database->startTransaction();
    try {
      $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'plan']);
      $this->fail('An ambiguous relationship must not be modified.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_relationship_identity_ambiguous:', $exception->getMessage());
      $transaction->rollBack();
    }
    unset($transaction);
    $rows = $database->select('dc_campaign_relationships', 'r')->fields('r')
      ->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(2, $rows);
    $this->assertSame(['{"trust":2}', '{"trust":2}'], array_column($rows, 'relationship_state'));

    $database->delete('dc_campaign_relationships')->condition('relationship_id', 'edge-two')->execute();
    $database->update('dc_campaign_relationships')->fields([
      'relationship_id' => 'campaign_npc--npc_guide--knows--campaign_npc--npc_scout',
      'target_id' => 'npc_other',
    ])->condition('relationship_id', 'edge-one')->execute();
    $transaction = $database->startTransaction();
    try {
      $service->seedStorylineContacts(42, $storyline, ['attachment_plan_id' => 'plan']);
      $this->fail('A conflicting relationship id must not be reused.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_relationship_identity_conflict:', $exception->getMessage());
      $transaction->rollBack();
    }
    unset($transaction);
    $row = $database->select('dc_campaign_relationships', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertSame('npc_other', $row['target_id']);
    $this->assertSame('{"trust":2}', $row['relationship_state']);
    $this->assertSame(1, (int) $database->select('dc_campaign_relationships', 'r')->countQuery()->execute()->fetchField());
  }

  public function testSeedPreservesEquivalentEdgeWithDifferentRelationshipId(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn(new class {
      public function fields(string $alias, array $fields = []): static { return $this; }
      public function condition(string $field, mixed $value, ?string $operator = NULL): static { return $this; }
      public function range(int $start, int $length): static { return $this; }
      public function execute(): static { return $this; }
      public function fetchField(): int { return 7; }
    });
    $database->expects($this->never())->method('insert');
    $database->expects($this->never())->method('update');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new class($database, $logger, $this->createMock(CampaignStateService::class)) extends RelationshipManagerService {
      public function seedEdge(array $edge): int {
        return $this->upsertCampaignRelationship(1, $edge, TRUE);
      }
    };

    $this->assertSame(0, $service->seedEdge([
      'relationship_id' => 'incoming-id',
      'source_type' => 'campaign_npc',
      'source_id' => 'npc_guide',
      'target_type' => 'campaign_npc',
      'target_id' => 'npc_scout',
      'relationship_type' => 'knows',
      'attitude' => 'hostile',
    ]));
  }

}
