<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\ItemStateService;
use Drupal\dungeoncrawler_content\Service\CampaignItemDefinitionStorage;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests inventory bulk calculations.
 *
 * @group dungeoncrawler_content
 * @group inventory
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\InventoryManagementService
 */
class InventoryManagementServiceTest extends UnitTestCase {

  public function testAntHaulBonusesChangeInventoryCapacityAndEncumbrance(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->with('porter')->willReturn([
      'abilities' => ['strength' => 10],
    ]);
    $effects = $this->createMock(EffectLifecycleService::class);
    $effects->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-ant-haul-encumbered',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['bulk_encumbered'],
        'value' => 3,
        'modifier_type' => 'untyped',
      ],
    ], [
      'definition_id' => 'spell-ant-haul-maximum',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['bulk_maximum'],
        'value' => 6,
        'modifier_type' => 'untyped',
      ],
    ]]);
    $modifiers = new CombatEffectModifierService(
      $effects,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $service = new InventoryManagementService(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $state,
      $modifiers
    );

    $this->assertSame(16.0, $service->getInventoryCapacity('porter'));
    $this->assertSame(
      'unencumbered',
      $service->getEncumbranceStatus(12, 10, 3, 6)
    );
    $this->assertSame(
      'encumbered',
      $service->getEncumbranceStatus(13, 10, 3, 6)
    );
    $this->assertSame(
      'immobilized',
      $service->getEncumbranceStatus(21, 10, 3, 6)
    );
  }

  private function addCanonicalItems(SqliteConnection $db, array $items): void {
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    foreach ($items as $item) {
      $db->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item', 'content_id' => $item, 'version' => '1.0.0',
        'name' => ucfirst($item), 'schema_data' => '{"item_type":"gear"}',
        'source_file' => 'definition_editor',
      ])->execute();
      $db->insert('dc_canonical_item_publications')->fields([
        'item_id' => $item, 'version' => '1.0.0',
        'source_data' => json_encode(['name' => ucfirst($item), 'schema_data' => '{"item_type":"gear"}']),
      ])->execute();
    }
  }

  public function testInventoryItemSourceCapturesRegistryContentAndAbsence(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT COLLATE NOCASE, content_id TEXT COLLATE NOCASE, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'torch', 'name' => 'Torch', 'schema_data' => '{"bulk":1}',
    ])->execute();
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class));
    $first = $service->describeStorylineInventoryItemSource('torch');
    $this->assertSame(['name' => 'Torch', 'schema' => ['bulk' => 1]], $first['snapshot']['registry_template']);
    $db->update('dungeoncrawler_content_registry')->fields(['name' => 'Changed torch', 'schema_data' => '{"bulk":1.0}'])
      ->condition('content_id', 'torch')->execute();
    $this->assertNotSame($first['snapshot_hash'], $service->describeStorylineInventoryItemSource('torch')['snapshot_hash']);
    $pinned = $service->normalizeStorylineInventoryItem(['id' => 'torch', 'name' => 'Local torch', 'type' => 'gear'], $first);
    $this->assertSame('Torch', $pinned['name']);
    $this->assertSame('1', $pinned['bulk']);
    $missing = $service->describeStorylineInventoryItemSource('missing');
    $this->assertNull($missing['snapshot']['registry_template']);
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'missing', 'name' => 'New registry item', 'schema_data' => '{"bulk":5}',
    ])->execute();
    $pinned_missing = $service->normalizeStorylineInventoryItem(['id' => 'missing', 'name' => 'Local item', 'type' => 'gear'], $missing);
    $this->assertSame('Local item', $pinned_missing['name']);
    $this->assertArrayNotHasKey('bulk', $pinned_missing);
    $tampered = $first;
    $tampered['snapshot']['registry_template']['name'] = 'Tampered';
    try {
      $service->normalizeStorylineInventoryItem(['id' => 'torch'], $tampered);
      $this->fail('A modified inventory source must not normalize an item.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_inventory_item_pin_integrity_invalid:torch', $e->getMessage());
    }

    try {
      $service->describeStorylineInventoryItemSource('TORCH');
      $this->fail('Collation-equivalent item IDs are not exact identities.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_inventory_item_source_invalid:TORCH', $e->getMessage());
    }
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'ITEM', 'content_id' => 'wrong-family', 'name' => 'Wrong family', 'schema_data' => '{}',
    ])->execute();
    try {
      $service->describeStorylineInventoryItemSource('wrong-family');
      $this->fail('Collation-equivalent families are not exact identities.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_inventory_item_source_invalid:wrong-family', $e->getMessage());
    }

    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'torch', 'name' => 'Duplicate', 'schema_data' => '{}',
    ])->execute();
    $this->expectExceptionMessage('storyline_inventory_item_source_ambiguous:torch');
    $service->describeStorylineInventoryItemSource('torch');
  }

  /**
   * Captures JSON shape while retaining historical v1 source validation.
   */
  public function testInventorySourcePreservesRegistryJsonShape(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'torch',
      'name' => 'Torch',
      'schema_data' => '{"nested":{},"amount":1.0}',
    ])->execute();
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class));
    $first = $service->describeStorylineInventoryItemSource('torch');
    $this->assertSame('storyline-inventory-item-source-v2', $first['snapshot']['schema_version']);
    $this->assertSame('{"nested":{},"amount":1.0}', $first['snapshot']['schema_data_json']);
    $db->update('dungeoncrawler_content_registry')->fields([
      'schema_data' => '{"nested":[],"amount":1.0}',
    ])->condition('content_id', 'torch')->execute();
    $second = $service->describeStorylineInventoryItemSource('torch');
    $this->assertSame($first['snapshot']['registry_template'], $second['snapshot']['registry_template']);
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $this->assertSame($first['snapshot']['registry_template'], $service->requireStorylineInventoryItemSource('torch', $first));

    $legacy = $first;
    $legacy['snapshot']['schema_version'] = 'storyline-inventory-item-source-v1';
    unset($legacy['snapshot']['schema_data_json']);
    $legacy['snapshot_hash'] = hash('sha256', json_encode($legacy['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $this->assertSame($legacy['snapshot']['registry_template'], $service->requireStorylineInventoryItemSource('torch', $legacy));

    foreach (['{"nested":{},"amount":2.0}', '[]', '{', NULL] as $encoded) {
      $invalid = $first;
      $invalid['snapshot']['schema_data_json'] = $encoded;
      $invalid['snapshot_hash'] = hash('sha256', json_encode($invalid['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      try {
        $service->requireStorylineInventoryItemSource('torch', $invalid);
        $this->fail('Invalid or inconsistent source JSON must be rejected.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_inventory_item_pin_invalid:torch', $exception->getMessage());
      }
    }
  }

  /**
   * Recorded sources survive registry edits and deletion without attestation.
   */
  public function testRecordedInventorySourceRetainsExactHistory(): void {
    [$service, $db] = $this->inventorySourceHistoryFixture();
    $pin = $service->describeStorylineInventoryItemSource('torch');
    $this->assertSame($pin, $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']));
    $this->assertSame($pin, $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']));
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_item_source_versions}')->fetchField());

    $db->update('dungeoncrawler_content_registry')->fields(['schema_data' => '{"nested":[],"bulk":1.0}'])
      ->condition('content_id', 'torch')->execute();
    try {
      $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
      $this->fail('A stale source cannot be recorded as current.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_inventory_item_source_revision_conflict:torch', $exception->getMessage());
    }
    $db->delete('dungeoncrawler_content_registry')->condition('content_id', 'torch')->execute();
    $this->assertSame($pin, $service->describeRecordedStorylineInventoryItemSource('torch', $pin['snapshot_hash']));
    $db->update('dc_canonical_item_source_versions')->fields(['source_data' => '{}'])->execute();
    $this->expectExceptionMessage('storyline_inventory_item_source_history_invalid:torch:');
    $service->describeRecordedStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
  }

  /**
   * Rejects absent and identity-mismatched historical references.
   */
  public function testRecordedInventorySourceRejectsMissingAndMismatchedReferences(): void {
    [$service, $db] = $this->inventorySourceHistoryFixture();
    $pin = $service->describeStorylineInventoryItemSource('torch');
    try {
      $service->describeRecordedStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
      $this->fail('A source that has not been recorded must not load.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertStringStartsWith('storyline_inventory_item_source_history_missing:torch:', $exception->getMessage());
    }
    $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
    try {
      $service->describeRecordedStorylineInventoryItemSource('other', $pin['snapshot_hash']);
      $this->fail('A source must not load under another item identity.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_inventory_item_source_history_invalid:other:', $exception->getMessage());
    }
    $db->delete('dungeoncrawler_content_registry')->condition('content_id', 'torch')->execute();
    try {
      $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
      $this->fail('A deleted source must not be recorded as current.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('storyline_inventory_item_source_missing:torch', $exception->getMessage());
    }
    $this->assertSame($pin, $service->describeRecordedStorylineInventoryItemSource('torch', $pin['snapshot_hash']));
  }

  /**
   * Missing history storage must not produce a successful result.
   */
  public function testRecordedInventorySourceRequiresHistoryStorage(): void {
    [$service, $db] = $this->inventorySourceHistoryFixture();
    $pin = $service->describeStorylineInventoryItemSource('torch');
    $db->schema()->dropTable('dc_canonical_item_source_versions');
    foreach (['record', 'read'] as $operation) {
      try {
        if ($operation === 'record') {
          $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
        }
        else {
          $service->describeRecordedStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
        }
        $this->fail('Missing history storage must fail closed.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('storyline_inventory_item_source_history_unavailable', $exception->getMessage());
      }
    }
  }

  /**
   * Failed or altered writes must roll back rather than claim source history.
   *
   * @dataProvider inventorySourceHistoryTriggerProvider
   */
  public function testRecordedInventorySourceRejectsAlteredWrites(string $trigger): void {
    [$service, $db] = $this->inventorySourceHistoryFixture();
    $pin = $service->describeStorylineInventoryItemSource('torch');
    $db->getClientConnection()->exec($trigger);
    try {
      $service->recordCurrentStorylineInventoryItemSource('torch', $pin['snapshot_hash']);
      $this->fail('An altered source-history write must fail.');
    }
    catch (\UnexpectedValueException | \OutOfBoundsException $exception) {
      $this->assertStringStartsWith('storyline_inventory_item_source_history_', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_item_source_versions}')->fetchField());
    $this->assertSame($pin, $service->describeStorylineInventoryItemSource('torch'));
  }

  /**
   * Simulated dropped and altered writes to history and current registry.
   */
  public static function inventorySourceHistoryTriggerProvider(): array {
    return [
      ["CREATE TRIGGER ignore_item_source BEFORE INSERT ON dc_canonical_item_source_versions BEGIN SELECT RAISE(IGNORE); END"],
      ["CREATE TRIGGER alter_item_source AFTER INSERT ON dc_canonical_item_source_versions BEGIN UPDATE dc_canonical_item_source_versions SET source_data = '{}' WHERE source_hash = NEW.source_hash; END"],
      ["CREATE TRIGGER alter_item_registry AFTER INSERT ON dc_canonical_item_source_versions BEGIN UPDATE dungeoncrawler_content_registry SET name = 'Changed' WHERE content_id = 'torch'; END"],
    ];
  }

  /**
   * Uses the module schema for isolated source history.
   */
  private function inventorySourceHistoryFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT, UNIQUE (content_type, content_id))');
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_item_source_versions', dungeoncrawler_content_schema()['dc_canonical_item_source_versions']);
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'torch',
      'name' => 'Torch',
      'schema_data' => '{"nested":{},"bulk":1.0}',
    ])->execute();
    return [
      new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)),
      $db,
    ];
  }

  /**
   * Item source captures require an object payload, not malformed JSON.
   */
  public function testInventorySourceRejectsInvalidRegistryPayloads(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'torch',
      'name' => 'Torch',
      'schema_data' => '{}',
    ])->execute();
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class));
    foreach (['{', 'null', '[]'] as $encoded) {
      $db->update('dungeoncrawler_content_registry')->fields(['schema_data' => $encoded])
        ->condition('content_id', 'torch')->execute();
      try {
        $service->describeStorylineInventoryItemSource('torch');
        $this->fail('Invalid item registry data must not be captured.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_inventory_item_source_invalid:torch', $exception->getMessage());
      }
    }
  }

  public function testInventorySeedUsesInventoryBeforeFallbackEquipment(): void {
    $service = new InspectableInventoryManagementService([]);
    $entries = $service->describeCharacterInventorySeed([
      'inventory' => ['carried' => [['id' => 'lantern', 'type' => 'gear']]],
      'equipment' => [['id' => 'ignored', 'equipped' => TRUE]],
    ]);
    $this->assertCount(1, $entries);
    $this->assertSame('lantern', $entries[0]['item']['id']);
    $this->assertSame('carried', $entries[0]['location']);
  }

  public function testInventorySeedFallsBackToNpcEquipmentAndDerivesIdentity(): void {
    $service = new InspectableInventoryManagementService([]);
    $entries = $service->describeCharacterInventorySeed([
      'npcDefinition' => ['equipment' => [['name' => 'Iron Shield', 'equipped' => TRUE]]],
    ]);
    $this->assertCount(1, $entries);
    $this->assertSame('iron_shield', $entries[0]['item']['id']);
    $this->assertSame('shield', $entries[0]['item']['type']);
    $this->assertSame('worn', $entries[0]['location']);
  }

  /**
   * @covers ::calculateCurrentBulk
   * @covers ::calculateCurrentBulkRecursive
   * @covers ::calculateItemBulk
   * @covers ::isContainer
   * @covers ::getContainerProperties
   */
  public function testCalculateCurrentBulkIncludesNestedContainerContents(): void {
    $service = new InspectableInventoryManagementService([
      'character:char-1' => [
        (object) [
          'item_instance_id' => 'pack-1',
          'quantity' => 1,
          'state_data' => json_encode([
            'id' => 'backpack',
            'name' => 'Backpack',
            'bulk' => 'L',
            'container_stats' => [
              'capacity' => 4,
              'capacity_reduction' => 1,
              'bulk_reduction' => 2,
              'access_time' => 'interact',
              'container_type' => 'backpack',
            ],
          ]),
        ],
      ],
      'container:pack-1' => [
        (object) [
          'item_instance_id' => 'rations-1',
          'quantity' => 3,
          'state_data' => json_encode([
            'id' => 'rations',
            'name' => 'Rations',
            'bulk' => '1',
          ]),
        ],
      ],
    ]);

    $this->assertSame(1.1, $service->calculateCurrentBulk('char-1', 'character', 42));
  }

  /**
   * @covers ::calculateCurrentBulk
   * @covers ::calculateCurrentBulkRecursive
   * @covers ::calculateItemBulk
   * @covers ::isContainer
   * @covers ::getContainerProperties
   */
  public function testBackpackBulkReductionDoesNotGoBelowZero(): void {
    $service = new InspectableInventoryManagementService([
      'character:char-1' => [
        (object) [
          'item_instance_id' => 'pack-1',
          'quantity' => 1,
          'state_data' => json_encode([
            'id' => 'backpack',
            'name' => 'Backpack',
            'bulk' => 'L',
            'container_stats' => [
              'capacity' => 4,
              'capacity_reduction' => 1,
              'bulk_reduction' => 2,
              'access_time' => 'interact',
              'container_type' => 'backpack',
            ],
          ]),
        ],
      ],
      'container:pack-1' => [
        (object) [
          'item_instance_id' => 'chalk-1',
          'quantity' => 1,
          'state_data' => json_encode([
            'id' => 'chalk',
            'name' => 'Chalk',
            'bulk' => '1',
          ]),
        ],
      ],
    ]);

    $this->assertSame(0.1, $service->calculateCurrentBulk('char-1', 'character', 42));
  }

  /**
   * @covers ::getBulkLocationTypesForOwnerType
   */
  public function testCharacterBulkCountsAllCharacterCarryLocations(): void {
    $service = new InspectableInventoryManagementService([]);

    $this->assertSame(
      ['carried', 'worn', 'equipped', 'stashed', 'character_inventory'],
      $service->exposeBulkLocationTypesForOwnerType('character')
    );
  }

  /**
   * @covers ::normalizeIncomingItemData
   * @covers ::buildPriceGpFromPrice
   * @covers ::normalizeBulkStorageValue
   */
  public function testNormalizeIncomingItemDataUsesCanonicalRegistryTemplate(): void {
    $service = new InspectableInventoryManagementService(
      [],
      [
        'longsword' => [
          'name' => 'Longsword',
          'schema' => [
            'item_type' => 'weapon',
            'hands' => '1',
            'bulk' => '1',
            'price' => ['gp' => 1, 'sp' => 0, 'cp' => 0, 'pp' => 0],
            'weapon_stats' => [
              'category' => 'martial',
              'group' => 'sword',
            ],
            'description' => 'Canonical longsword text.',
          ],
        ],
      ]
    );

    $item = $service->exposeNormalizeIncomingItemData([
      'id' => 'longsword',
      'name' => 'Longsword',
      'type' => 'weapon',
      'bulk' => 1,
      'damage' => '1d8 S',
    ]);

    $this->assertSame('longsword', $item['id']);
    $this->assertSame('weapon', $item['item_type']);
    $this->assertSame('weapon', $item['type']);
    $this->assertSame('1', $item['bulk']);
    $this->assertSame(1.0, $item['price_gp']);
    $this->assertSame('martial', $item['weapon_stats']['category']);
    $this->assertSame('Canonical longsword text.', $item['description']);
    $this->assertSame('1d8 S', $item['damage']);
    $this->assertSame([
      'equippable' => TRUE,
      'equip_slot' => 'held',
      'worn_slot' => NULL,
      'hand_slots_required' => 1,
      'consumable' => FALSE,
      'consumes_on_use' => FALSE,
      'container' => FALSE,
      'stackable' => FALSE,
    ], $item['inventory_metadata']);
  }

  /**
   * @covers ::validateItemData
   * @covers ::normalizeBulkValue
   */
  public function testValidateItemDataRejectsInvalidBulk(): void {
    $service = new InspectableInventoryManagementService([]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid bulk value: heavy');
    $service->exposeValidateItemData([
      'id' => 'bad-pack',
      'name' => 'Bad Pack',
      'type' => 'adventuring_gear',
      'bulk' => 'heavy',
    ]);
  }

  /**
   * @covers ::calculateItemBulk
   * @covers ::normalizeBulkValue
   */
  public function testCalculateItemBulkSupportsNumericBulkStrings(): void {
    $service = new InspectableInventoryManagementService([]);

    $this->assertSame(4.0, $service->exposeCalculateItemBulk([
      'bulk' => '2',
    ], 2));
  }

  /**
   * @covers ::validateAddCapacity
   * @covers ::calculateItemBulk
   */
  public function testValidateAddCapacityRejectsOverfilledContainer(): void {
    $service = new InspectableInventoryManagementService(
      [],
      [],
      [
        'container:pack-1' => 3.5,
      ],
      [
        'container:pack-1' => 4.0,
      ],
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Cannot add item: would exceed capacity');
    $service->exposeValidateAddCapacity(
      'pack-1',
      'container',
      ['id' => 'rations', 'name' => 'Rations', 'type' => 'adventuring_gear', 'bulk' => '1'],
      1,
      42,
    );
  }

  /**
   * @covers ::normalizeIncomingItemData
   * @covers ::buildInventoryMetadata
   */
  public function testNormalizeIncomingItemDataBuildsConsumableAndContainerMetadata(): void {
    $service = new InspectableInventoryManagementService([]);

    $potion = $service->exposeNormalizeIncomingItemData([
      'id' => 'healing-potion',
      'name' => 'Healing Potion',
      'item_type' => 'consumable',
      'bulk' => 'L',
      'consumable_stats' => [
        'consumable_type' => 'potion',
        'activate' => ['actions' => '1'],
      ],
    ]);
    $this->assertTrue($potion['inventory_metadata']['consumable']);
    $this->assertTrue($potion['inventory_metadata']['consumes_on_use']);
    $this->assertFalse($potion['inventory_metadata']['container']);
    $this->assertTrue($potion['inventory_metadata']['stackable']);

    $backpack = $service->exposeNormalizeIncomingItemData([
      'id' => 'backpack',
      'name' => 'Backpack',
      'item_type' => 'adventuring_gear',
      'bulk' => 'L',
      'equippable' => TRUE,
      'equip_slot' => 'worn',
      'worn_slot' => 'worn',
      'hand_slots_required' => 0,
      'container_stats' => [
        'capacity' => 4,
      ],
    ]);
    $this->assertTrue($backpack['inventory_metadata']['equippable']);
    $this->assertSame('worn', $backpack['inventory_metadata']['equip_slot']);
    $this->assertSame('worn', $backpack['inventory_metadata']['worn_slot']);
    $this->assertSame(0, $backpack['inventory_metadata']['hand_slots_required']);
    $this->assertTrue($backpack['inventory_metadata']['container']);
    $this->assertFalse($backpack['inventory_metadata']['consumable']);

    $goggles = $service->exposeNormalizeIncomingItemData([
      'id' => 'goggles-of-night',
      'name' => 'Goggles of Night',
      'item_type' => 'wondrous_item',
      'bulk' => 'L',
      'equippable' => TRUE,
      'equip_slot' => 'worn',
      'worn_slot' => 'eyes',
      'hand_slots_required' => 0,
    ]);
    $this->assertTrue($goggles['inventory_metadata']['equippable']);
    $this->assertSame('worn', $goggles['inventory_metadata']['equip_slot']);
    $this->assertSame('eyes', $goggles['inventory_metadata']['worn_slot']);

    $usageOnlyItem = $service->exposeNormalizeIncomingItemData([
      'id' => 'legacy-usage-only-item',
      'name' => 'Legacy Usage Only Item',
      'item_type' => 'wondrous_item',
      'bulk' => 'L',
      'usage' => 'worn eyewear',
    ]);
    $this->assertFalse($usageOnlyItem['inventory_metadata']['equippable']);
    $this->assertNull($usageOnlyItem['inventory_metadata']['equip_slot']);
    $this->assertNull($usageOnlyItem['inventory_metadata']['worn_slot']);
  }

  /**
   * @covers ::getCharacterInventoryFromInstances
   */
  public function testGetInventoryKeepsArmorAndShieldSeparate(): void {
    $service = new InspectableInventoryManagementService([
      'character:char-1' => [
        (object) [
          'item_instance_id' => 'armor-1',
          'item_id' => 'chain-mail',
          'quantity' => 1,
          'location_type' => 'worn',
          'state_data' => json_encode([
            'id' => 'chain-mail',
            'name' => 'Chain Mail',
            'item_type' => 'armor',
            'bulk' => '2',
          ]),
        ],
        (object) [
          'item_instance_id' => 'shield-1',
          'item_id' => 'wooden-shield',
          'quantity' => 1,
          'location_type' => 'worn',
          'state_data' => json_encode([
            'id' => 'wooden-shield',
            'name' => 'Wooden Shield',
            'item_type' => 'shield',
            'bulk' => '1',
          ]),
        ],
      ],
    ]);

    $service->setCharacterStateForTest($this->createMock(CharacterStateService::class));
    $inventory = $service->getInventory('char-1', 'character', 42);

    $this->assertSame('chain-mail', $inventory['worn']['armor']['id']);
    $this->assertSame('wooden-shield', $inventory['worn']['shield']['id']);
  }

  /**
   * @covers ::getCharacterInventoryFromInstances
   * @covers ::hydrateCharacterInventoryItemRow
   * @covers ::normalizeCharacterInventoryLocationType
   */
  public function testGetInventoryHydratesLegacyCharacterInventoryRowsFromRegistry(): void {
    $service = new InspectableInventoryManagementService(
      [
        'character:char-1' => [
          (object) [
            'item_instance_id' => 'armor-1',
            'item_id' => 'leather',
            'quantity' => 1,
            'location_type' => 'character_inventory',
            'state_data' => json_encode([
              'condition' => 'new',
              'source' => 'character_creation',
            ]),
          ],
          (object) [
            'item_instance_id' => 'goggles-1',
            'item_id' => 'goggles-of-night',
            'quantity' => 1,
            'location_type' => 'equipped',
            'state_data' => json_encode([
              'equippable' => TRUE,
              'equip_slot' => 'worn',
              'worn_slot' => 'eyes',
            ]),
          ],
        ],
      ],
      [
        'leather' => [
          'name' => 'Leather Armor',
          'schema' => [
            'item_type' => 'armor',
            'bulk' => '1',
          ],
        ],
        'goggles-of-night' => [
          'name' => 'Goggles of Night',
          'schema' => [
            'item_type' => 'wondrous_item',
            'bulk' => 'L',
          ],
        ],
      ]
    );

    $service->setCharacterStateForTest($this->createMock(CharacterStateService::class));
    $inventory = $service->getInventory('char-1', 'character', 42);

    $this->assertCount(1, $inventory['carried']);
    $this->assertSame('Leather Armor', $inventory['carried'][0]['name']);
    $this->assertSame('carried', $inventory['carried'][0]['location']);
    $this->assertSame('armor', $inventory['carried'][0]['inventory_metadata']['equip_slot']);
    $this->assertTrue($inventory['carried'][0]['inventory_metadata']['equippable']);
    $this->assertCount(1, $inventory['worn']['accessories']);
    $this->assertSame('Goggles of Night', $inventory['worn']['accessories'][0]['name']);
    $this->assertSame('worn', $inventory['worn']['accessories'][0]['location']);
  }

  /**
   * Other owner types can use the same reference as a character.
   */
  public function testCharacterInventoryRowsExcludeOtherOwners(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, location_type TEXT, location_ref TEXT)');
    foreach (['carried', 'worn', 'equipped', 'stashed', 'character_inventory', 'room', 'container'] as $location) {
      $db->insert('dc_campaign_item_instances')->fields([
        'campaign_id' => 1,
        'item_instance_id' => $location,
        'location_type' => $location,
        'location_ref' => '42',
      ])->execute();
    }
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 2,
      'item_instance_id' => 'other-campaign',
      'location_type' => 'carried',
      'location_ref' => '42',
    ])->execute();
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {
      public function rowsForTest(bool $lock): array {
        return $this->loadCharacterInventoryInstanceRows('42', 1, $lock);
      }
    };
    foreach ([FALSE, TRUE] as $lock) {
      $ids = array_column($service->rowsForTest($lock), 'item_instance_id');
      sort($ids);
      $this->assertSame(['carried', 'character_inventory', 'equipped', 'stashed', 'worn'], $ids);
    }
  }

  public function testTransientCampaignItemDoesNotReadCanonicalDefinition(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {
      public function normalizeForTest(array $item): array {
        return $this->normalizeIncomingItemData($item, 42);
      }

      public function hydrateForTest(array $row): array {
        return $this->hydrateCharacterInventoryItemRow($row);
      }

      protected function getRegistryItemTemplate(string $item_id): ?array {
        throw new \LogicException('Campaign-generated item must not read the canonical registry.');
      }
    };
    $source = [
      'id' => 'magic-blade',
      'name' => 'Summoned blade',
      'item_type' => 'weapon',
      'bulk' => 'L',
      'transient_campaign_item' => ['schema_version' => 'transient-campaign-item-v1'],
    ];
    $incoming = $service->normalizeForTest($source);
    $this->assertSame('Summoned blade', $incoming['name']);
    $this->assertSame('weapon', $incoming['item_type']);
    $hydrated = $service->hydrateForTest([
      'campaign_id' => 42,
      'item_id' => 'magic-blade',
      'item_instance_id' => 'item-1',
      'quantity' => 1,
      'location_type' => 'carried',
      'state_data' => json_encode($source, JSON_THROW_ON_ERROR),
    ]);
    $this->assertSame('Summoned blade', $hydrated['name']);
    $this->assertSame('L', $hydrated['bulk']);
  }

  public function testStorylineGeneratedPublishedItemCanInstantiateForCampaign(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, version TEXT, source_file TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => 'resonance_sample',
      'name' => 'Resonance Sample',
      'version' => '1.0.1',
      'source_file' => 'storyline_generated',
      'schema_data' => '{"item_type":"artifact"}',
    ])->execute();

    $row = (new CampaignItemDefinitionStorage($db))->ensurePublished(7, 'resonance_sample');

    $this->assertSame('1.0.1', $row['source_version']);
    $this->assertSame('Resonance Sample', $row['name']);
  }

  public function testInventoryHydratesCampaignItemDefinition(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT, version TEXT)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_id TEXT, item_instance_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 42, 'content_type' => 'item', 'content_id' => 'torch',
      'source_content_id' => 'torch', 'source_version' => '1.0.0',
      'name' => 'Campaign torch', 'schema_data' => '{"item_type":"gear","bulk":2}',
    ])->execute();
    $db->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'torch', 'version' => '1.0.0',
      'source_data' => json_encode(['name' => 'Original torch', 'schema_data' => '{"item_type":"gear","bulk":1}'], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'torch', 'version' => '2.0.0',
      'source_data' => json_encode(['name' => 'Current torch', 'schema_data' => '{"item_type":"gear","bulk":5}'], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'torch', 'name' => 'Changed torch',
      'schema_data' => '{"item_type":"gear","bulk":5}', 'version' => '2.0.0',
    ])->execute();
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {
      public function hydrateForTest(array $row): array {
        return $this->hydrateCharacterInventoryItemRow($row);
      }

      public function normalizeForTest(array $item, int $campaign_id): array {
        return $this->normalizeIncomingItemData($item, $campaign_id);
      }

      protected function assertOwnerInventoryCompositionReady(string $owner_id, string $owner_type, ?int $campaign_id): void {}
    };
    $row = [
      'campaign_id' => 42, 'item_id' => 'torch', 'item_instance_id' => 'torch-1',
      'quantity' => 1, 'location_type' => 'carried',
      'state_data' => '{"condition":"worn"}',
    ];
    $item = $service->hydrateForTest($row);
    $this->assertSame('Campaign torch', $item['name']);
    $this->assertSame('2', $item['bulk']);
    $this->assertSame('worn', $item['condition']);
    $row['state_data'] = json_encode([
      'description' => 'Old description',
      'traits' => ['old-trait'],
      'weapon_stats' => ['damage' => '1d8'],
      'container_stats' => ['capacity' => 20],
      'inventory_metadata' => ['equippable' => TRUE, 'container' => TRUE],
      'equip_slot' => 'held',
      'condition' => 'damaged',
      'quest_association' => 'quest-1',
    ], JSON_THROW_ON_ERROR);
    $item = $service->hydrateForTest($row);
    foreach (['description', 'traits', 'weapon_stats', 'container_stats', 'equip_slot'] as $field) {
      $this->assertArrayNotHasKey($field, $item);
    }
    $this->assertFalse($item['inventory_metadata']['equippable']);
    $this->assertFalse($item['inventory_metadata']['container']);
    $this->assertSame('damaged', $item['condition']);
    $this->assertSame('quest-1', $item['quest_association']);
    $row['state_data'] = '{"condition":"worn"}';
    $incoming = $service->normalizeForTest(['id' => 'torch', 'name' => 'Current torch'], 42);
    $this->assertSame('Campaign torch', $incoming['name']);
    $this->assertSame('2', $incoming['bulk']);
    $this->assertArrayNotHasKey('source_item_version', $incoming);
    $db->insert('dc_campaign_item_instances')->fields($row + ['location_ref' => 'actor'])->execute();
    $this->assertSame(2.0, $service->calculateCurrentBulk('actor', 'character', 42));

    $row['state_data'] = '{"source_item_version":"missing"}';
    $this->assertSame('Campaign torch', $service->hydrateForTest($row)['name']);
    $row['state_data'] = '{"source_item_version":null}';
    $this->assertSame('Campaign torch', $service->hydrateForTest($row)['name']);
    $row['state_data'] = '{"source_item_version":"missing"}';
    $db->delete('dc_canonical_item_publications')->execute();
    $db->delete('dungeoncrawler_content_registry')->execute();
    $this->assertSame('Campaign torch', $service->hydrateForTest($row)['name']);
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 42, 'item_id' => 'torch', 'item_instance_id' => 'torch-2',
      'location_type' => 'container', 'location_ref' => 'pack', 'quantity' => 1,
      'state_data' => '{"name":"Old torch","bulk":5,"condition":"worn"}',
    ])->execute();
    $container = $service->getInventory('pack', 'container', 42);
    $this->assertSame('Campaign torch', $container['items'][0]['state']['name']);
    $this->assertSame('2', $container['items'][0]['state']['bulk']);
    $this->assertSame('worn', $container['items'][0]['state']['condition']);
    $this->assertSame(2.0, $container['totalBulk']);
  }

  public function testContainerCapacityAndTransferUseCampaignDefinitions(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_id TEXT, item_instance_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT)');
    foreach ([1 => 3, 2 => 9] as $campaign_id => $capacity) {
      $db->insert('dc_campaign_content_registry')->fields([
        'campaign_id' => $campaign_id, 'content_type' => 'item', 'content_id' => 'bag',
        'name' => 'Bag', 'schema_data' => json_encode(['item_type' => 'gear', 'container_stats' => ['capacity' => $capacity]]),
      ])->execute();
      $db->insert('dc_campaign_item_instances')->fields([
        'campaign_id' => $campaign_id, 'item_id' => 'bag', 'item_instance_id' => 'bag-1',
        'location_type' => 'carried', 'location_ref' => 'actor', 'quantity' => 1,
        'state_data' => '{"container_stats":{"capacity":20}}',
      ])->execute();
    }
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'stone',
      'name' => 'Stone', 'schema_data' => '{"item_type":"gear","bulk":4}',
    ])->execute();
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {

      public function calculateCurrentBulk(string $owner_id, string $owner_type = 'character', ?int $campaign_id = NULL): float {
        return 0.0;
      }

      public function verifyForTest(array $item): array {
        return $this->verifyTransferPreconditions(
          ['owner_id' => 'actor', 'owner_type' => 'character'],
          ['owner_id' => 'bag-1', 'owner_type' => 'container', 'location_type' => 'container'],
          $item, 1, 1
        );
      }

    };
    $this->assertSame(3.0, $service->getInventoryCapacity('bag-1', 'container', 1));
    $this->assertSame(9.0, $service->getInventoryCapacity('bag-1', 'container', 2));
    $result = $service->verifyForTest([
      'campaign_id' => 1, 'item_id' => 'stone', 'item_instance_id' => 'stone-1',
      'quantity' => 1, 'state_data' => '{"bulk":"L"}',
    ]);
    $this->assertFalse($result['valid']);
    $this->assertStringContainsString('item bulk: 4', $result['errors'][0]);
    $db->update('dc_campaign_content_registry')->fields([
      'schema_data' => '{"item_type":"container","capacity":5}',
    ])->condition('campaign_id', 1)->condition('content_id', 'bag')->execute();
    $this->assertSame(5.0, $service->getInventoryCapacity('bag-1', 'container', 1));
    $db->update('dc_campaign_content_registry')->fields([
      'schema_data' => '{"item_type":"gear"}',
    ])->condition('campaign_id', 1)->condition('content_id', 'bag')->execute();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('campaign_container_capacity_missing:1:bag-1');
    $service->getInventoryCapacity('bag-1', 'container', 1);
  }

  public function testTransferMutationsAreScopedAndUseCampaignItemName(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_id TEXT, item_instance_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'stone',
      'name' => 'Campaign stone', 'schema_data' => '{"item_type":"gear"}',
    ])->execute();
    foreach ([1, 2] as $campaign_id) {
      foreach (['full', 'partial'] as $id) {
        $db->insert('dc_campaign_item_instances')->fields([
          'campaign_id' => $campaign_id, 'item_id' => 'stone', 'item_instance_id' => $id,
          'location_type' => 'carried', 'location_ref' => 'actor', 'quantity' => 2,
          'state_data' => '{"name":"Old stone"}',
        ])->execute();
      }
    }
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {

      public function moveForTest(array $row, int $quantity): array {
        return $this->applyTransferMutation(
          ['owner_id' => 'actor', 'owner_type' => 'character'],
          ['owner_id' => 'bag', 'owner_type' => 'container', 'location_type' => 'container'],
          $row, $quantity, 1, 'transfer'
        );
      }

    };
    foreach (['full' => 2, 'partial' => 1] as $id => $quantity) {
      $row = $db->select('dc_campaign_item_instances', 'i')->fields('i')
        ->condition('campaign_id', 1)->condition('item_instance_id', $id)->execute()->fetchAssoc();
      $result = $service->moveForTest($row, $quantity);
      $this->assertSame('Campaign stone', $result['item_name']);
      $other = $db->select('dc_campaign_item_instances', 'i')->fields('i')
        ->condition('campaign_id', 2)->condition('item_instance_id', $id)->execute()->fetchAssoc();
      $this->assertSame('actor', $other['location_ref']);
      $this->assertSame(2, (int) $other['quantity']);
    }
  }

  /**
   * Inventory cannot hydrate a row using a different state-supplied identity.
   */
  public function testInventoryRejectsConflictingInstanceIdentity(): void {
    $service = new InspectableInventoryManagementService([
      'character:char-1' => [
        (object) [
          'item_instance_id' => 'item-1',
          'item_id' => 'torch',
          'state_data' => '{"id":"other"}',
        ],
      ],
    ], [
      'other' => ['name' => 'Wrong definition', 'schema' => []],
    ]);

    $service->setCharacterStateForTest($this->createMock(CharacterStateService::class));
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('item_instance_state_identity_conflict:item-1:id');
    $service->getInventory('char-1', 'character', 42);
  }

  /**
   * New and split instances retain their own identity in stored state.
   */
  public function testNewAndSplitItemsKeepMatchingStoredIdentity(): void {
    [$service, $db] = $this->itemWriteFixture();
    $item = ['id' => 'torch', 'item_id' => 'torch', 'item_instance_id' => 'old'];
    $created = $service->createTestItem($item);
    $row = $db->select('dc_campaign_item_instances', 'i')->fields('i')
      ->condition('item_instance_id', $created)->execute()->fetchAssoc();
    $this->assertSame($created, ItemStateService::decodeStoredInstanceState($row)['item_instance_id']);

    $split = $service->splitTestItem($row);
    $split_row = $db->select('dc_campaign_item_instances', 'i')->fields('i')
      ->condition('item_instance_id', $split)->execute()->fetchAssoc();
    $state = ItemStateService::decodeStoredInstanceState($split_row);
    $this->assertNotSame($created, $split);
    $this->assertSame($split, $state['item_instance_id']);
    $this->assertSame($created, $state['_transfer']['moved_from_instance_id']);
    $this->assertSame('torch', $split_row['item_id']);
  }

  /**
   * Reject conflicting item identities before inserting an instance.
   */
  public function testNewItemRejectsConflictingDefinitionIdentity(): void {
    [$service, $db] = $this->itemWriteFixture();
    try {
      $service->createTestItem(['id' => 'torch', 'item_id' => 'other']);
      $this->fail('A conflicting item identity must not be persisted.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString(':item_id', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  /**
   * Invalid split sources must not create another instance.
   */
  public function testSplitRejectsConflictingSourceIdentity(): void {
    [$service, $db] = $this->itemWriteFixture();
    try {
      $service->splitTestItem([
        'item_instance_id' => 'source',
        'item_id' => 'torch',
        'state_data' => '{"id":"other"}',
      ]);
      $this->fail('A conflicting source must not be copied.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('item_instance_state_identity_conflict:source:id', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  /**
   * Seed validation occurs before any item from the collection is inserted.
   */
  public function testInventorySeedPreflightsEveryIdentity(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $this->addCanonicalItems($db, ['torch', 'rope']);
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->once())->method('getState')->willReturn([
        'inventory' => [
          'carried' => [
            ['id' => 'torch', 'name' => 'Torch', 'type' => 'gear'],
            ['id' => 'rope', 'item_id' => 'other', 'name' => 'Rope', 'type' => 'gear'],
          ],
        ],
      ]);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(): int {
        return $this->materializeCharacterInventoryInstancesFromState('1', 1);
      }

    };
    try {
      $service->materializeTestInventory();
      $this->fail('A conflicting seed must not be materialized.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringContainsString(':item_id', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  /**
   * A racing bootstrap must not seed over an already populated inventory.
   */
  public function testInventorySeedPreservesExistingInstance(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))');
    $existing = [
      'campaign_id' => 1,
      'item_instance_id' => 'bootstrap_1_torch_1',
      'item_id' => 'torch',
      'location_type' => 'worn',
      'location_ref' => '1',
      'quantity' => 7,
      'state_data' => '{"id":"torch","condition":"used"}',
      'created' => 10,
      'updated' => 20,
    ];
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->exactly(2))->method('assertStorylineInventoryCompositionReady')
      ->willReturnCallback(function (string $id, ?int $campaign, bool $lock) use ($db, $existing): void {
        $this->assertTrue($db->inTransaction());
        $this->assertTrue($lock);
        $count = $db->select('dc_campaign_item_instances', 'i')->countQuery()->execute()->fetchField();
        if ((int) $count === 0) {
          $db->insert('dc_campaign_item_instances')->fields($existing)->execute();
        }
      });
    $state->expects($this->never())->method('getState');
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(): int {
        return $this->materializeCharacterInventoryInstancesFromState('1', 1);
      }

    };
    $this->assertSame(1, $service->materializeTestInventory());
    $this->assertSame(1, $service->materializeTestInventory());
    $row = $db->select('dc_campaign_item_instances', 'i')->fields('i')
      ->condition('campaign_id', 1)
      ->condition('item_instance_id', 'bootstrap_1_torch_1')->execute()->fetchAssoc();
    $this->assertEquals($existing, $row);
    $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_item_instances} WHERE item_instance_id = 'bootstrap_1_rope_2'")->fetchField());
  }

  /**
   * A colliding seed must not adopt a different instance or definition.
   *
   * @dataProvider conflictingInventorySeedProvider
   */
  public function testInventorySeedRejectsCollidingIdentity(string $existing_instance, string $existing_item): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT COLLATE NOCASE, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $this->addCanonicalItems($db, ['torch', 'rope']);
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_instance_id' => $existing_instance,
      'item_id' => $existing_item,
      'location_type' => 'carried',
      'location_ref' => 'other',
      'quantity' => 1,
      'state_data' => '{}',
      'created' => 10,
      'updated' => 10,
    ])->execute();
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->willReturn([
      'inventory' => [
        'carried' => [
          ['id' => 'rope', 'name' => 'Rope', 'type' => 'gear'],
          ['id' => 'torch', 'item_instance_id' => 'chosen', 'name' => 'Torch', 'type' => 'gear'],
        ],
      ],
    ]);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(): int {
        return $this->materializeCharacterInventoryInstancesFromState('1', 1);
      }

    };
    try {
      $service->materializeTestInventory();
      $this->fail('A colliding seed must not be accepted.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_inventory_seed_identity_conflict:chosen', $exception->getMessage());
    }
    $rows = $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame($existing_instance, $rows[0]['item_instance_id']);
    $this->assertSame($existing_item, $rows[0]['item_id']);
  }

  /**
   * Existing instance and item identifiers must match exactly.
   */
  public static function conflictingInventorySeedProvider(): array {
    return [
      'different item' => ['chosen', 'rope'],
      'collated instance' => ['CHOSEN', 'torch'],
    ];
  }

  /**
   * A failed seed insertion rolls back items inserted earlier in the batch.
   */
  public function testInventorySeedInsertionFailureRollsBackBatch(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query("CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT CHECK(item_id != 'rope'), location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))");
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $this->addCanonicalItems($db, ['torch', 'rope']);
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->willReturn([
      'inventory' => [
        'carried' => [
          ['id' => 'torch', 'name' => 'Torch', 'type' => 'gear'],
          ['id' => 'rope', 'name' => 'Rope', 'type' => 'gear'],
        ],
      ],
    ]);
    $state->expects($this->exactly(2))->method('assertStorylineInventoryCompositionReady')
      ->with('1', 1, TRUE);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(): int {
        return $this->materializeCharacterInventoryInstancesFromState('1', 1);
      }

    };
    try {
      $service->materializeTestInventory();
      $this->fail('A failed seed write must be surfaced.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  /**
   * @dataProvider inventorySyncFailures
   */
  public function testInventorySyncFailureRollsBackItemRemoval(\Throwable $failure): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY)');
    $db->query('INSERT INTO {dc_campaign_characters} (id) VALUES (1)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, location_ref TEXT, quantity INTEGER)');
    $db->query("INSERT INTO {dc_campaign_item_instances} VALUES (1, 'item', '1', 1)");
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->willThrowException($failure);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {
      protected function shouldSyncCharacterStateOwner(string $character_id): bool {
        return TRUE;
      }

      protected function getCharacterInventoryFromInstances(string $character_id, ?int $campaign_id = NULL): array {
        return [];
      }
    };
    try {
      $service->removeItemFromInventory('1', 'character', 'item', 1, 1);
      $this->fail('A failed state sync must roll back item removal.');
    }
    catch (\Throwable $exception) {
      $this->assertSame($failure, $exception);
    }
    $this->assertSame(1, (int) $db->query("SELECT quantity FROM {dc_campaign_item_instances} WHERE item_instance_id = 'item'")->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  public static function inventorySyncFailures(): array {
    return [
      [new \RuntimeException('state sync failed')],
      [new \Error('state sync failed')],
    ];
  }

  /**
   * Equipping a same-named instance must not modify another campaign.
   */
  public function testArmorPenaltyUpdatesOnlySelectedCampaign(): void {
    [$service, $db] = $this->armorLocationFixture();
    $other = $db->select('dc_campaign_item_instances', 'i')->fields('i')->condition('campaign_id', 2)->execute()->fetchAssoc();
    $service->changeItemLocation('1', 'character', 'armor', 'worn', 1);
    $selected = $db->select('dc_campaign_item_instances', 'i')->fields('i')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('worn', $selected['location_type']);
    $item_state = json_decode($selected['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($item_state['str_penalty_active']);
    $this->assertSame(-2, $item_state['str_penalty_check_penalty']);
    $this->assertSame($other, $db->select('dc_campaign_item_instances', 'i')->fields('i')->condition('campaign_id', 2)->execute()->fetchAssoc());
  }

  public function testArmorPenaltyClearsWhenCampaignRequirementIsRemoved(): void {
    [$service, $db] = $this->armorLocationFixture();
    $db->update('dc_campaign_content_registry')->fields([
      'schema_data' => '{"type":"armor"}',
    ])->condition('campaign_id', 1)->execute();
    $db->update('dc_campaign_item_instances')->fields([
      'state_data' => '{"type":"armor","armor_stats":{"str_req":3},"str_penalty_active":true,"str_penalty_check_penalty":-1}',
    ])->condition('campaign_id', 1)->execute();
    $service->changeItemLocation('1', 'character', 'armor', 'worn', 1);
    $state = json_decode($db->select('dc_campaign_item_instances', 'i')->fields('i', ['state_data'])
      ->condition('campaign_id', 1)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('str_penalty_active', $state);
    $this->assertArrayNotHasKey('str_penalty_check_penalty', $state);
  }

  public function testSaleUsesCampaignItemPriceAndTaboo(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, character_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_ref TEXT, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_characters')->fields(['id' => 1, 'character_data' => '{"currency":{"gp":0}}'])->execute();
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1, 'item_instance_id' => 'relic-1', 'item_id' => 'relic',
      'location_ref' => '1', 'state_data' => '{"price_gp":100,"sell_taboo":false}',
    ])->execute();
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'relic', 'name' => 'Relic',
      'schema_data' => '{"item_type":"gear","price_gp":4,"sell_taboo":true}',
    ])->execute();
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {
      public function removeItemFromInventory(string $owner_id, string $owner_type, string $item_instance_id, int $quantity = 1, ?int $campaign_id = NULL): array {
        return ['success' => TRUE];
      }
    };
    $blocked = $service->sellItem('1', 'character', 'relic-1', FALSE, 1);
    $this->assertFalse($blocked['success']);
    $this->assertTrue($blocked['sell_taboo']);
    $result = $service->sellItem('1', 'character', 'relic-1', TRUE, 1);
    $this->assertSame(200, $result['currency_credited_cp']);
    $data = json_decode($db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(2, $data['currency']['gp']);
    $db->update('dc_campaign_content_registry')->fields([
      'schema_data' => '{"item_type":"gear"}',
    ])->condition('campaign_id', 1)->execute();
    $result = $service->sellItem('1', 'character', 'relic-1', TRUE, 1);
    $this->assertArrayNotHasKey('currency_credited_cp', $result);
    $data = json_decode($db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(2, $data['currency']['gp']);
    $db->update('dc_campaign_content_registry')->fields([
      'schema_data' => '{"item_type":"gear","sell_taboo":false}',
    ])->condition('campaign_id', 1)->execute();
    $db->update('dc_campaign_item_instances')->fields([
      'state_data' => '{"sell_taboo":true,"sell_taboo_message":"Cursed"}',
    ])->condition('campaign_id', 1)->execute();
    $blocked = $service->sellItem('1', 'character', 'relic-1', FALSE, 1);
    $this->assertTrue($blocked['sell_taboo']);
    $this->assertSame('Cursed', $blocked['message']);
  }

  /**
   * An unscoped ambiguous item ID must not mutate either campaign.
   */
  public function testArmorLocationRejectsAmbiguousCampaign(): void {
    [$service, $db] = $this->armorLocationFixture();
    try {
      $service->changeItemLocation('1', 'character', 'armor', 'worn');
      $this->fail('An ambiguous item instance cannot be equipped.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('inventory_item_instance_ambiguous:armor', $exception->getMessage());
    }
    $this->assertSame(2, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_item_instances} WHERE location_type = 'carried'")->fetchField());
  }

  /**
   * Builds two campaign instances sharing their human-readable identifier.
   */
  private function armorLocationFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY)');
    $db->insert('dc_campaign_characters')->fields(['id' => 1])->execute();
    $db->query("CREATE TABLE {dc_campaign_item_instances} (id INTEGER PRIMARY KEY, campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, position_h3 TEXT DEFAULT '', state_data TEXT, updated INTEGER)");
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    foreach ([1, 2] as $campaign) {
      $db->insert('dc_campaign_content_registry')->fields([
        'campaign_id' => $campaign,
        'content_type' => 'item',
        'content_id' => 'chain',
        'name' => 'Chain',
        'schema_data' => '{"type":"armor","armor_stats":{"str_req":3,"check_penalty":-2}}',
      ])->execute();
      $db->insert('dc_campaign_item_instances')->fields([
        'id' => $campaign,
        'campaign_id' => $campaign,
        'item_instance_id' => 'armor',
        'item_id' => 'chain',
        'location_type' => 'carried',
        'location_ref' => '1',
        'state_data' => '{"type":"armor","armor_stats":{"str_req":3,"check_penalty":-1}}',
        'updated' => 1,
      ])->execute();
    }
    $state = $this->createMock(CharacterStateService::class);
    $state->method('getState')->with('1', 1)->willReturn(['abilities' => ['strength' => 1]]);
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * {@inheritdoc}
       */
      public function getInventory(string $owner_id, string $owner_type = 'character', ?int $campaign_id = NULL): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      protected function shouldSyncCharacterStateOwner(string $character_id): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      protected function logInventoryOperation(string $operation, string $owner_id, string $owner_type, ?int $campaign_id, array $context): void {}

    };
    return [$service, $db];
  }

  /**
   * Unbound currency transfers still persist both balances.
   */
  public function testCurrencyTransferUsesCampaignRowsWithoutInventoryGuards(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uid INTEGER, character_data TEXT, state_data TEXT)');
    foreach ([1 => 1, 2 => 5] as $id => $gold) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id,
        'character_data' => json_encode(['currency' => ['gp' => $gold]], JSON_THROW_ON_ERROR),
        'state_data' => '{}',
      ])->execute();
    }
    $db->query('CREATE TABLE {dc_campaign_log} (campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, created INTEGER)');
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->never())->method('assertStorylineInventoryCompositionReady');
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $state);
    $result = $service->transferCurrencyTransaction(
      ['owner_id' => '2', 'owner_type' => 'character'],
      ['owner_id' => '1', 'owner_type' => 'character'],
      'gp', 1, 1,
    );
    $this->assertTrue($result['success']);
    $first = json_decode($db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField(), TRUE);
    $second = json_decode($db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 2')->fetchField(), TRUE);
    $this->assertSame(2, $first['inventory']['currency']['gp']);
    $this->assertSame(4, $second['inventory']['currency']['gp']);
    $this->assertFalse($db->inTransaction());
  }

  /**
   * A purchase commits currency only when item creation succeeds.
   *
   * @dataProvider purchaseWriteOutcomes
   */
  public function testUnboundPurchaseIsAtomic(bool $fail_item_write): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, character_data TEXT, state_data TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'character_data' => '{"currency":{"gp":5}}',
      'state_data' => '{}',
    ])->execute();
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->once())->method('assertStorylineInventoryCompositionReady')
      ->with('1', 1, TRUE)
      ->willReturnCallback(function () use ($db): void {
        $this->assertTrue($db->inTransaction());
      });
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $state) extends InventoryManagementService {

      /**
       * Whether the simulated item write fails.
       */
      public bool $failItemWrite = FALSE;

      /**
       * Simulates the downstream item write.
       */
      public function addItemToInventory(string $owner_id, string $owner_type, array $item, string $location = 'carried', int $quantity = 1, ?int $campaign_id = NULL): array {
        if ($this->failItemWrite) {
          throw new \RuntimeException('item_write_failed');
        }
        return ['success' => TRUE];
      }

    };
    $service->failItemWrite = $fail_item_write;
    try {
      $result = $service->purchaseItem('1', ['id' => 'torch', 'price_gp' => 1], 'downtime', 1, 1);
      $this->assertFalse($fail_item_write);
      $this->assertTrue($result['success']);
    }
    catch (\RuntimeException $exception) {
      $this->assertTrue($fail_item_write);
      $this->assertSame('item_write_failed', $exception->getMessage());
    }
    $row = $db->query('SELECT character_data, state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchAssoc();
    $character_data = json_decode($row['character_data'], TRUE);
    $this->assertSame($fail_item_write ? 5 : 4, $character_data['currency']['gp']);
    $this->assertFalse($db->inTransaction());
  }

  /**
   * Successful and failing downstream item writes.
   */
  public static function purchaseWriteOutcomes(): array {
    return [[FALSE], [TRUE]];
  }

  /**
   * Legacy consume validation still reads a valid, unbound inventory.
   */
  public function testConsumeValidationForUnboundCharacter(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_characters')->fields(['id' => 1])->execute();
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 2, 'content_type' => 'item', 'content_id' => 'potion',
      'name' => 'Potion', 'schema_data' => '{"item_type":"consumable"}',
    ])->execute();
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 2,
      'item_instance_id' => 'potion-instance',
      'item_id' => 'potion',
      'location_ref' => '1',
      'quantity' => 2,
      'state_data' => '{"name":"Potion"}',
    ])->execute();
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->never())->method('assertStorylineInventoryCompositionReady');
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $state);
    $source = ['owner_id' => '1', 'owner_type' => 'character'];
    $result = $service->validateConsumeItemTransaction($source, 'potion-instance', 1, 2);
    $this->assertTrue($result['valid']);
    $this->assertSame('potion', $result['item']['item_id']);
    $this->assertFalse($service->validateConsumeItemTransaction($source, 'potion-instance', 0, 2)['valid']);
  }

  /**
   * Creates real item-instance storage for write-path checks.
   */
  private function itemWriteFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER)');
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {

      /**
       * Creates one item for the test.
       */
      public function createTestItem(array $item): string {
        return $this->createItemInstance('owner', 'character', $item, 'carried', 2, 1);
      }

      /**
       * Splits one item for the test.
       */
      public function splitTestItem(array $row): string {
        return $this->createTransferredItemInstance('other', 'carried', $row, 1, 1, 'transfer');
      }

    };
    return [$service, $db];
  }

  /**
   * @covers ::loadCharacterCurrency
   */
  public function testLoadCharacterCurrencyConvertsFractionalGoldIntoCopper(): void {
    $service = new InspectableInventoryManagementService([]);

    $currency = $service->exposeLoadCharacterCurrency([
      'inventory' => [
        'currency' => ['cp' => 0, 'sp' => 0, 'gp' => 0.04, 'pp' => 0],
      ],
      'gold' => 0.04,
    ]);

    $this->assertSame([
      'cp' => 4,
      'sp' => 0,
      'gp' => 0,
      'pp' => 0,
    ], $currency);
  }

  /**
   * @covers ::buildTransferItemSummary
   */
  public function testBuildTransferItemSummaryUsesCanonicalFallbacks(): void {
    $service = new InspectableInventoryManagementService([]);

    $named = $service->exposeBuildTransferItemSummary([
      'item_id' => 'healing-potion',
      'quantity' => 2,
      'state_data' => json_encode(['name' => 'Healing Potion']),
    ], 'fallback-1');
    $unnamed = $service->exposeBuildTransferItemSummary([
      'item_id' => 'longsword',
      'quantity' => 1,
      'state_data' => 'not-json',
    ], 'fallback-2');

    $this->assertSame('fallback-1', $named['item_instance_id']);
    $this->assertSame('Healing Potion', $named['item_name']);
    $this->assertSame(2, $named['available_quantity']);
    $this->assertSame('fallback-2', $unnamed['item_instance_id']);
    $this->assertSame('longsword', $unnamed['item_name']);
  }

}

/**
 * Inventory service test double that avoids the database layer.
 */
class InspectableInventoryManagementService extends InventoryManagementService {

  /**
   * @param array<string, array<int, object>> $rows
   *   Bulk rows keyed by owner_type:owner_id.
   * @param array<string, array{name: string, schema: array<string, mixed>}> $templates
   *   Registry item templates keyed by item id.
   */
  public function __construct(
    private array $rows,
    private array $templates = [],
    private array $bulkByOwner = [],
    private array $capacityByOwner = [],
  ) {
    $options = ['database' => ':memory:'];
    $this->database = new SqliteConnection(SqliteConnection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT)');
    $this->database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    $this->database->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER)');
    $sources = $this->templates;
    foreach ($this->rows as $item_rows) {
      foreach ($item_rows as $row) {
        $id = (string) ($row->item_id ?? '');
        if ($id === '' || isset($sources[$id])) {
          continue;
        }
        $data = json_decode((string) ($row->state_data ?? '{}'), TRUE);
        $sources[$id] = ['name' => (string) ($data['name'] ?? $id), 'schema' => $data];
      }
    }
    foreach ($sources as $id => $source) {
      $this->database->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item', 'content_id' => $id, 'version' => '1.0.0',
        'name' => $source['name'], 'schema_data' => json_encode($source['schema'], JSON_THROW_ON_ERROR),
        'source_file' => 'definition_editor',
      ])->execute();
      $this->database->insert('dc_canonical_item_publications')->fields([
        'item_id' => $id, 'version' => '1.0.0',
        'source_data' => json_encode(['name' => $source['name'], 'schema_data' => json_encode($source['schema'])]),
      ])->execute();
      $this->database->insert('dc_campaign_content_registry')->fields([
        'campaign_id' => 42, 'content_type' => 'item', 'content_id' => $id,
        'source_content_id' => $id, 'source_version' => '1.0.0',
        'name' => $source['name'], 'schema_data' => json_encode($source['schema'], JSON_THROW_ON_ERROR),
        'created' => 1, 'updated' => 1,
      ])->execute();
    }
  }

  /**
   * Supplies the character authority for inventory reads.
   */
  public function setCharacterStateForTest(CharacterStateService $state): void {
    $this->characterStateService = $state;
  }

  /**
   * The in-memory bulk fixture has no backing character or item tables.
   */
  /**
   * Exposes bulk location mapping for tests.
   */
  public function exposeBulkLocationTypesForOwnerType(string $owner_type): array {
    return $this->getBulkLocationTypesForOwnerType($owner_type);
  }

  /**
   * Exposes item normalization for tests.
   */
  public function exposeNormalizeIncomingItemData(array $item): array {
    return $this->normalizeIncomingItemData($item);
  }

  /**
   * Exposes item validation for tests.
   */
  public function exposeValidateItemData(array $item): void {
    $this->validateItemData($item);
  }

  /**
   * Exposes item bulk calculation for tests.
   */
  public function exposeCalculateItemBulk(array $item_state, int $quantity = 1): float {
    return $this->calculateItemBulk($item_state, $quantity);
  }

  /**
   * Exposes add-capacity validation for tests.
   */
  public function exposeValidateAddCapacity(
    string $owner_id,
    string $owner_type,
    array $item,
    int $quantity = 1,
    ?int $campaign_id = NULL,
  ): void {
    $this->validateAddCapacity($owner_id, $owner_type, $item, $quantity, $campaign_id);
  }

  /**
   * Exposes currency loading for tests.
   */
  public function exposeLoadCharacterCurrency(array $character_data, ?array $runtime_state = NULL): array {
    return $this->loadCharacterCurrency('test-character', $character_data, $runtime_state);
  }

  /**
   * Exposes transfer item summary builder for tests.
   */
  public function exposeBuildTransferItemSummary(array $item_row, string $fallback_item_instance_id): array {
    return $this->buildTransferItemSummary($item_row, $fallback_item_instance_id);
  }

  /**
   * {@inheritdoc}
   */
  protected function loadBulkItemRows(
    string $owner_id,
    string $owner_type,
    ?int $campaign_id = NULL
  ): array {
    return $this->rows[$owner_type . ':' . $owner_id] ?? [];
  }

  /**
   * {@inheritdoc}
   */
  protected function getCharacterInventoryFromInstances(
    string $character_id,
    ?int $campaign_id = NULL
  ): array {
    $inventory = [
      'worn' => [
        'weapons' => [],
        'armor' => NULL,
        'shield' => NULL,
        'accessories' => [],
      ],
      'carried' => [],
      'equipped' => [],
      'stashed' => [],
      'currency' => ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0],
      'totalBulk' => 0,
      'encumbrance' => 'unencumbered',
    ];

    foreach ($this->rows['character:' . $character_id] ?? [] as $item_row) {
      $item_data = $this->hydrateCharacterInventoryItemRow([
        'campaign_id' => (int) $campaign_id,
        'item_instance_id' => $item_row->item_instance_id ?? '',
        'item_id' => $item_row->item_id ?? '',
        'quantity' => (int) ($item_row->quantity ?? 1),
        'location_type' => $item_row->location_type ?? 'carried',
        'state_data' => $item_row->state_data ?? '{}',
      ]);

      if (($item_data['location'] ?? '') !== 'worn') {
        $inventory['carried'][] = $item_data;
        continue;
      }

      $type = $item_data['type'] ?? $item_data['item_type'] ?? 'accessory';
      $equip_slot = (string) ($item_data['inventory_metadata']['equip_slot'] ?? '');
      if ($type === 'weapon' || $equip_slot === 'held') {
        $inventory['worn']['weapons'][] = $item_data;
      }
      elseif ($type === 'armor' || $equip_slot === 'armor') {
        $inventory['worn']['armor'] = $item_data;
      }
      elseif ($type === 'shield' || $equip_slot === 'shield') {
        $inventory['worn']['shield'] = $item_data;
      }
      else {
        $inventory['worn']['accessories'][] = $item_data;
      }
    }

    return \Drupal\dungeoncrawler_content\Service\CharacterEquipmentSlotHelper::normalizeInventory($inventory);
  }

  /**
   * {@inheritdoc}
   */
  protected function getRegistryItemTemplate(string $item_id): ?array {
    return $this->templates[$item_id] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function calculateCurrentBulk(
    string $owner_id,
    string $owner_type = 'character',
    ?int $campaign_id = NULL
  ): float {
    $key = $owner_type . ':' . $owner_id;
    if (array_key_exists($key, $this->bulkByOwner)) {
      return $this->bulkByOwner[$key];
    }

    return parent::calculateCurrentBulk($owner_id, $owner_type, $campaign_id);
  }

  /**
   * {@inheritdoc}
   */
  public function getInventoryCapacity(
    string $owner_id,
    string $owner_type = 'character',
    ?int $campaign_id = NULL
  ): float {
    $key = $owner_type . ':' . $owner_id;
    if (array_key_exists($key, $this->capacityByOwner)) {
      return $this->capacityByOwner[$key];
    }

    return parent::getInventoryCapacity($owner_id, $owner_type, $campaign_id);
  }

}
