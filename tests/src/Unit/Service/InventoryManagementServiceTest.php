<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests inventory bulk calculations.
 *
 * @group dungeoncrawler_content
 * @group inventory
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\InventoryManagementService
 */
class InventoryManagementServiceTest extends UnitTestCase {

  public function testInventoryItemSourceCapturesRegistryContentAndAbsence(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options
    );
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
  ) {}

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
    string $owner_type = 'character'
  ): float {
    $key = $owner_type . ':' . $owner_id;
    if (array_key_exists($key, $this->capacityByOwner)) {
      return $this->capacityByOwner[$key];
    }

    return parent::getInventoryCapacity($owner_id, $owner_type);
  }

}
