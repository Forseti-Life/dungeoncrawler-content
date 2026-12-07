<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectInstanceService;
use Drupal\dungeoncrawler_content\Service\ItemEffectTargetAdapter;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class ItemEffectTargetAdapterTest extends UnitTestCase {

  public function testAppliesTypedDamageAndBrokenStateToCanonicalItem(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 12,
      'campaign_id' => 8,
      'item_instance_id' => 'item-44',
      'state_data' => json_encode([
        'hit_points' => [
          'current' => 10,
          'maximum' => 12,
          'broken_threshold' => 6,
        ],
        'hardness' => 2,
      ]),
    ])->execute();
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );
    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'item-44'],
      [
        'kind' => 'damage',
        'components' => [[
          'amount' => 7,
          'damage_type' => 'fire',
        ]],
      ],
      ['campaign_id' => 8]
    );
    $state = json_decode((string) $database->query('SELECT state_data FROM {dc_campaign_item_instances} WHERE id = 12')->fetchField(), TRUE);
    $this->assertSame(5, $state['hit_points']['current']);
    $this->assertTrue($state['broken']);
    $this->assertFalse($state['destroyed']);
    $this->assertSame('item-44', $result['item_instance_id']);
  }

  public function testForceMovesUnattendedCampaignItemWithinBulkAndDistanceLimits(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 8,
      'content_type' => 'item',
      'content_id' => 'cup',
      'source_content_id' => 'cup',
      'source_version' => '1.0.0',
      'name' => 'Campaign cup',
      'schema_data' => '{"bulk":"L"}',
    ])->execute();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 13,
      'campaign_id' => 8,
      'item_instance_id' => 'item-hand-target',
      'item_id' => 'cup',
      'location_type' => 'room',
      'location_ref' => 'room-a',
      'state_data' => json_encode([
        'bulk' => 3,
        'placement' => [
          'room_id' => 'room-a',
          'hex' => ['q' => 0, 'r' => 0],
        ],
      ]),
    ])->execute();
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );

    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'item-hand-target'],
      [
        'kind' => 'forced_movement',
        'to' => ['q' => 4, 'r' => 0],
        'max_distance_ft' => 20,
        'max_bulk' => 1,
      ],
      ['campaign_id' => 8]
    );

    $this->assertSame(
      ['q' => 4, 'r' => 0],
      $result['state']['placement']['hex']
    );
    $stored = json_decode((string) $database
      ->query('SELECT state_data FROM {dc_campaign_item_instances} WHERE id = 13')
      ->fetchField(), TRUE);
    $this->assertSame(
      ['q' => 4, 'r' => 0],
      $stored['placement']['hex']
    );
  }

  public function testTelekineticMovementRejectsBulkOrRangeViolations(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 8,
      'content_type' => 'item',
      'content_id' => 'heavy',
      'source_content_id' => 'heavy',
      'source_version' => '1.0.0',
      'name' => 'Heavy campaign object',
      'schema_data' => '{"bulk":2}',
    ])->execute();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 15,
      'campaign_id' => 8,
      'item_instance_id' => 'item-heavy',
      'item_id' => 'heavy',
      'location_type' => 'room',
      'location_ref' => 'room-a',
      'state_data' => '{"bulk":"L","placement":{"room_id":"room-a","hex":{"q":0,"r":0}}}',
    ])->execute();
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );

    $this->expectException(\InvalidArgumentException::class);
    $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'item-heavy'],
      [
        'kind' => 'movement',
        'to' => ['q' => 4, 'r' => 0],
        'max_distance_ft' => 20,
        'max_bulk' => 1,
      ],
      ['campaign_id' => 8]
    );
  }

  public function testMovesTransientCampaignItemUsingItsOwnBulk(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 16,
      'campaign_id' => 8,
      'item_instance_id' => 'generated-item',
      'item_id' => 'generated',
      'location_type' => 'room',
      'location_ref' => 'room-a',
      'state_data' => '{"transient_campaign_item":{},"bulk":"L","placement":{"hex":{"q":0,"r":0}}}',
    ])->execute();
    $adapter = new ItemEffectTargetAdapter($database, $this->createMock(EffectInstanceService::class));
    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'generated-item'],
      ['kind' => 'movement', 'to' => ['q' => 1, 'r' => 0], 'max_distance_ft' => 5, 'max_bulk' => 1],
      ['campaign_id' => 8]
    );
    $this->assertSame(['q' => 1, 'r' => 0], $result['state']['placement']['hex']);
  }

  public function testReadAuraInspectsCampaignItemDefinition(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 8,
      'content_type' => 'item',
      'content_id' => 'wand',
      'source_content_id' => 'wand',
      'source_version' => '1.0.0',
      'name' => 'Campaign wand',
      'schema_data' => '{"magical":true,"magic_stats":{"school":"illusion"}}',
    ])->execute();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 14,
      'campaign_id' => 8,
      'item_instance_id' => 'campaign-wand-1',
      'item_id' => 'wand',
      'location_type' => 'inventory',
      'location_ref' => 'caster',
      'state_data' => '{}',
    ])->execute();
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );

    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'campaign-wand-1'],
      ['kind' => 'inspect', 'inspect_type' => 'magic_aura'],
      ['campaign_id' => 8]
    );

    $this->assertTrue($result['magical']);
    $this->assertSame('illusion', $result['school']);
    $this->assertSame('wand', $result['item_id']);
  }

  public function testDetectPoisonInspectsTransientItemWithoutMutation(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 15,
      'campaign_id' => 8,
      'item_instance_id' => 'cloak-1',
      'item_id' => 'poisonous_cloak',
      'location_type' => 'inventory',
      'location_ref' => 'caster',
      'state_data' => json_encode([
        'transient_campaign_item' => [],
        'poisons' => ['wyvern venom'],
      ]),
    ])->execute();
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );

    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'cloak-1'],
      [
        'kind' => 'inspect',
        'inspection_type' => 'poison',
        'include_details' => TRUE,
      ],
      ['campaign_id' => 8]
    );

    $this->assertTrue($result['poisonous']);
    $this->assertContains('wyvern venom', $result['poison_types']);
    $this->assertSame('cloak-1', $result['item_instance_id']);
  }

  public function testLegacyActorSourceMarkerDoesNotBlockItemEffects(): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 8,
      'state_data' => '{"storyline_actor_source_hash":"marker"}',
    ])->execute();
    $effects = $this->createMock(EffectInstanceService::class);
    $effects->expects($this->once())->method('upsertTargetEffectInstance')->willReturn(['applied' => TRUE]);
    $adapter = new ItemEffectTargetAdapter($database, $effects);
    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'item-44'],
      ['kind' => 'modifier_effect'],
      ['campaign_id' => 8],
    );
    $this->assertTrue($result['effect_instance']['applied']);
  }

  /**
   * Effect writes stay inside the guard transaction and roll back on failure.
   *
   * @dataProvider effectWriteOutcomes
   */
  public function testEffectMutationUsesGuardTransaction(bool $fail): void {
    $database = $this->fixture();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 12,
      'campaign_id' => 8,
      'item_instance_id' => 'item-44',
      'state_data' => '{}',
    ])->execute();
    $effects = $this->createMock(EffectInstanceService::class);
    $effects->expects($this->once())->method('upsertTargetEffectInstance')
      ->willReturnCallback(function () use ($database, $fail): array {
        $this->assertTrue($database->inTransaction());
        $database->update('dc_campaign_item_instances')->fields(['state_data' => '{"changed":true}'])
          ->condition('id', 12)->execute();
        if ($fail) {
          throw new \RuntimeException('effect_write_failed');
        }
        return ['id' => 1];
      });
    $adapter = new ItemEffectTargetAdapter($database, $effects);
    try {
      $result = $adapter->applyMutation(
        ['scope' => 'item', 'id' => 'item-44'],
        ['kind' => 'effect_instance_upsert'],
        ['campaign_id' => 8]
      );
      $this->assertFalse($fail);
      $this->assertSame(['id' => 1], $result['effect_instance']);
    }
    catch (\RuntimeException $exception) {
      $this->assertTrue($fail);
      $this->assertSame('effect_write_failed', $exception->getMessage());
    }
    $this->assertSame(
      $fail ? '{}' : '{"changed":true}',
      $database->query('SELECT state_data FROM {dc_campaign_item_instances} WHERE id = 12')->fetchField(),
    );
    $this->assertFalse($database->inTransaction());
  }

  /**
   * Successful and failing effect writes.
   */
  public static function effectWriteOutcomes(): array {
    return [[FALSE], [TRUE]];
  }

  private function fixture(): Connection {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_item_instances} (id INTEGER PRIMARY KEY, campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, state_data TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    foreach ([
      'cup' => '{"bulk":"L"}',
      'heavy' => '{"bulk":2}',
      'wand' => '{"magical":true,"magic_stats":{"school":"evocation"}}',
    ] as $id => $schema) {
      $database->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item', 'content_id' => $id, 'version' => '2.0.0',
      ])->execute();
      $database->insert('dc_canonical_item_publications')->fields([
        'item_id' => $id, 'version' => '2.0.0',
        'source_data' => json_encode(['name' => $id, 'schema_data' => $schema]),
      ])->execute();
    }
    return $database;
  }

}
