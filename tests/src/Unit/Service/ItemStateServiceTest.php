<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Exception\LegacyCampaignArchivedException;
use Drupal\dungeoncrawler_content\Service\CampaignLifecycleService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ItemInstanceStore;
use Drupal\dungeoncrawler_content\Service\ItemStateService;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectRef;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Owner-assembly tests for the canonical item current-state authority (Phase 3).
 *
 * ItemStateService owns the single-item current-state assembly, binds the
 * canonical definition explicitly, and guards the owning campaign. These tests
 * mock the pure persistence lane (ItemInstanceStore), the definition authority
 * (CanonicalDefinitionService), and the campaign lifecycle guard.
 *
 * @group dungeoncrawler_content
 * @group item_state
 */
class ItemStateServiceTest extends TestCase {

  /**
   * A definition ref returned by the definition authority for a valid item.
   *
   * @return array<string,string>
   */
  private function definitionRef(string $item_id = 'dagger'): array {
    return [
      'definition_id' => $item_id,
      'family' => 'item',
      'label' => ucfirst($item_id),
      'category' => 'weapon',
      'source_table' => 'dc_campaign_content_registry',
    ];
  }

  /**
   * Build a service with a stubbed store row and definition/lifecycle behavior.
   *
   * @param array<string,mixed>|null $row
   */
  private function service(
    ?array $row,
    array $definition_ref = NULL,
    bool $archived = FALSE,
    ?\Throwable $definition_exception = NULL,
  ): ItemStateService {
    $store = $this->createMock(ItemInstanceStore::class);
    $store->method('loadInstanceRow')->willReturn($row);

    $definitions = $this->createMock(CanonicalDefinitionService::class);
    if ($definition_exception !== NULL) {
      $definitions->method('campaignItemDefinitionRef')->willThrowException($definition_exception);
    }
    else {
      $definitions->method('campaignItemDefinitionRef')->willReturn($definition_ref ?? $this->definitionRef());
    }

    $lifecycle = $this->createMock(CampaignLifecycleService::class);
    if ($archived) {
      $lifecycle->method('assertLaunchable')->willThrowException(
        new LegacyCampaignArchivedException('legacy_campaign_archived: campaign 310 is archived and cannot be launched or read by the current runtime.')
      );
    }

    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '1.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    return new ItemStateService($store, $definitions, $lifecycle, $db);
  }

  /**
   * A raw item-instance row.
   *
   * @param array<string,mixed> $overrides
   *
   * @return array<string,mixed>
   */
  private function row(array $overrides = []): array {
    return $overrides + [
      'item_instance_id' => 'inst-1',
      'item_id' => 'dagger',
      'campaign_id' => 986,
      'location_type' => 'carried',
      'location_ref' => '5435',
      'quantity' => 1,
      'state_data' => '{}',
      'created' => 1000,
      'updated' => 2000,
    ];
  }

  /**
   * Inventory-held item: owner is the character, not equipped.
   */
  public function testInventoryHeldItem(): void {
    $state = $this->service($this->row())->getState('inst-1', 986);

    $this->assertSame('inst-1', $state['item_instance_id']);
    $this->assertSame('dagger', $state['item_id']);
    $this->assertSame(986, $state['campaign_id']);
    $this->assertSame(['type' => 'character', 'ref' => '5435'], $state['owner']);
    $this->assertArrayNotHasKey('version', $state['definition']);
    $this->assertFalse($state['flags']['equipped']);
    $this->assertFalse($state['flags']['consumed']);
  }

  public function testRoomStatesUseCurrentRoomInstances(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '1.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    $db->query('CREATE TABLE {dc_campaign_item_instances} (item_instance_id TEXT, item_id TEXT, campaign_id INTEGER, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER)');
    foreach ([
      ['inst-1', 986, 'room', 'room-a', '{"hidden":true}'],
      ['inst-2', 986, 'room', 'room-a', '{}'],
      ['carried', 986, 'carried', 'room-a', '{}'],
      ['other-room', 986, 'room', 'room-b', '{}'],
      ['other-campaign', 987, 'room', 'room-a', '{}'],
    ] as [$id, $campaign, $type, $room, $state]) {
      $db->insert('dc_campaign_item_instances')->fields([
        'item_instance_id' => $id, 'item_id' => 'dagger', 'campaign_id' => $campaign,
        'location_type' => $type, 'location_ref' => $room, 'quantity' => 1,
        'state_data' => $state, 'created' => 1000, 'updated' => 2000,
      ])->execute();
    }
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('campaignItemDefinitionRef')->willReturn($this->definitionRef());
    $lifecycle = $this->createMock(CampaignLifecycleService::class);
    $service = new ItemStateService(new ItemInstanceStore($db), $definitions, $lifecycle, $db);
    $states = $service->getRoomStates(986, 'room-a');
    $this->assertSame(['inst-1', 'inst-2'], array_column($states, 'item_instance_id'));
    $this->assertTrue($states[0]['flags']['hidden']);
    $this->assertSame(['type' => 'room', 'ref' => 'room-a', 'container' => NULL, 'slot' => NULL], $states[0]['location']);
    $this->assertSame([], $service->getRoomStates(986, 'empty'));
  }

  public function testTransientRuntimeItemUsesItsInstanceAsDefinitionAuthority(): void {
    $row = $this->row([
      'item_id' => 'healing_plaster',
      'state_data' => json_encode([
        'id' => 'healing_plaster',
        'name' => 'Healing Plaster',
        'type' => 'consumable',
        'transient_campaign_item' => [
          'schema_version' => 'transient-campaign-item-v1',
          'source_definition' => 'spell:healing_plaster',
          'created_at' => 1000,
          'expires_at' => 1600,
        ],
      ], JSON_THROW_ON_ERROR),
    ]);

    $service = $this->service($row);
    $state = $service->getState('inst-1', 986);

    $this->assertArrayNotHasKey('version', $state);
    $this->assertArrayNotHasKey('version', $state['definition']);
    $this->assertArrayNotHasKey('source_hash', $state['definition']);
    $this->assertSame(
      'dc_campaign_item_instances',
      $state['definition']['source_table']
    );
    $this->assertSame('consumable', $state['definition']['category']);
    $envelope = $service->getObjectState(ObjectRef::create('item', 'inst-1', ['campaign_id' => 986]))->toArray();
    $this->assertNull($envelope['version']);
    $this->assertArrayNotHasKey('definition_version', $envelope['projection']);
  }

  public function testVersionedInstanceUsesCampaignDefinitionWithoutVersion(): void {
    $store = $this->createMock(ItemInstanceStore::class);
    $store->method('loadInstanceRow')->willReturn($this->row([
      'state_data' => '{"source_item_version":"1.0.0"}',
    ]));
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->once())->method('campaignItemDefinitionRef')
      ->willReturn($this->definitionRef());
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '1.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    $service = new ItemStateService($store, $definitions, $this->createMock(CampaignLifecycleService::class), $db);
    $this->assertArrayNotHasKey('version', $service->getState('inst-1', 986)['definition']);
  }

  public function testItemUsesCampaignCopyWhenCanonicalChanges(): void {
    $store = $this->createMock(ItemInstanceStore::class);
    $store->method('loadInstanceRow')->willReturn($this->row([
      'state_data' => '{"source_item_version":"1.0.0"}',
    ]));
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT)');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'dagger', 'version' => '3.0.0',
    ])->execute();
    $db->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'dagger', 'version' => '3.0.0',
      'source_data' => json_encode(['name' => 'Canonical dagger', 'schema_data' => '{"item_type":"weapon"}']),
    ])->execute();
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '2.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    $definitions = new CanonicalDefinitionService($db, new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator());
    $service = new ItemStateService($store, $definitions, $this->createMock(CampaignLifecycleService::class), $db);
    $definition = $service->getState('inst-1', 986)['definition'];
    $this->assertArrayNotHasKey('version', $definition);
    $this->assertSame('Campaign dagger', $definition['label']);
    $this->assertSame('dc_campaign_content_registry', $definition['source_table']);
  }

  public function testStaleInstancePinDoesNotSelectCanonicalVersion(): void {
    $store = $this->createMock(ItemInstanceStore::class);
    $store->method('loadInstanceRow')->willReturn($this->row([
      'state_data' => '{"source_item_version":null}',
    ]));
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->once())->method('campaignItemDefinitionRef')
      ->willReturn($this->definitionRef());
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '1.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    $service = new ItemStateService($store, $definitions, $this->createMock(CampaignLifecycleService::class), $db);

    $this->assertArrayNotHasKey('version', $service->getState('inst-1', 986)['definition']);
  }

  /**
   * Single-item reads cannot resolve mutable definitions in a bound campaign.
   */
  public function testBoundCampaignActorDoesNotBlockItemReads(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, schema_data TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 986, 'content_type' => 'item', 'content_id' => 'dagger',
      'source_content_id' => 'dagger', 'source_version' => '1.0.0',
      'name' => 'Campaign dagger', 'schema_data' => '{"item_type":"weapon"}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 986,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => '{}',
    ])->execute();
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 1,
      'actor_uuid' => '11111111-1111-1111-1111-111111111111',
      'campaign_id' => 986,
      'instance_id' => 'actor',
      'actor_id' => 'actor',
      'source_character_id' => 10,
      'source_hash' => str_repeat('a', 64),
    ])->execute();
    $store = $this->createMock(ItemInstanceStore::class);
    $store->method('loadInstanceRow')->willReturnCallback(
      fn(string $id): array => $this->row(['location_type' => $id])
    );
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('campaignItemDefinitionRef')->willReturn($this->definitionRef());
    $lifecycle = $this->createMock(CampaignLifecycleService::class);
    $service = new ItemStateService($store, $definitions, $lifecycle, $db);
    foreach (['carried', 'container', 'room'] as $location) {
      $state = $service->getState($location, 986);
      $this->assertSame('dc_campaign_content_registry', $state['definition']['source_table']);
    }
  }

  /**
   * Invalid stored data cannot select or impersonate another item source.
   */
  public function testInvalidInstanceStateFailsBeforeDefinitionResolution(): void {
    foreach ([
      ['{', 'item_instance_state_invalid:inst-1'],
      ['null', 'item_instance_state_invalid:inst-1'],
      ['[]', 'item_instance_state_invalid:inst-1'],
      ['{"id":"other"}', 'item_instance_state_identity_conflict:inst-1:id'],
      ['{"item_id":"other"}', 'item_instance_state_identity_conflict:inst-1:item_id'],
      ['{"item_instance_id":"other"}', 'item_instance_state_identity_conflict:inst-1:item_instance_id'],
    ] as [$data, $expected]) {
      $service = $this->service($this->row(['state_data' => $data]));
      try {
        $service->getState('inst-1', 986);
        $this->fail('Invalid item state must not be used.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame($expected, $exception->getMessage());
      }
    }
  }

  /**
   * Equipped item: worn/equipped location projects equipped=true with a slot.
   */
  public function testEquippedItem(): void {
    $row = $this->row([
      'location_type' => 'worn',
      'state_data' => json_encode(['inventory_metadata' => ['equip_slot' => 'armor']]),
    ]);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertTrue($state['flags']['equipped']);
    $this->assertSame('armor', $state['location']['slot']);
    $this->assertSame('character', $state['owner']['type']);
  }

  /**
   * Room-located item: owner kind is room, container is null.
   */
  public function testRoomLocatedItem(): void {
    $row = $this->row(['location_type' => 'room', 'location_ref' => 'tavern_entrance']);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertSame(['type' => 'room', 'ref' => 'tavern_entrance'], $state['owner']);
    $this->assertNull($state['location']['container']);
  }

  /**
   * Container-located item: owner kind is container and container ref is set.
   */
  public function testContainerLocatedItem(): void {
    $row = $this->row(['location_type' => 'container', 'location_ref' => 'chest_7']);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertSame('container', $state['owner']['type']);
    $this->assertSame('chest_7', $state['location']['container']);
  }

  /**
   * World-located item: owner kind is room (world placement).
   */
  public function testWorldLocatedItem(): void {
    $row = $this->row(['location_type' => 'world', 'location_ref' => 'overworld']);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertSame('room', $state['owner']['type']);
  }

  /**
   * Stack quantity is preserved and stackable flag reflects metadata.
   */
  public function testStackQuantity(): void {
    $row = $this->row([
      'quantity' => 7,
      'state_data' => json_encode(['inventory_metadata' => ['stackable' => TRUE]]),
    ]);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertSame(7, $state['quantity']);
    $this->assertTrue($state['flags']['stackable']);
  }

  /**
   * Consumed state: explicit consumed flag or zero quantity projects consumed.
   */
  public function testConsumedState(): void {
    $row = $this->row(['quantity' => 0, 'state_data' => json_encode(['consumed' => TRUE])]);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertTrue($state['flags']['consumed']);
  }

  /**
   * Hidden state: hidden flag projects hidden=true and visibility=hidden.
   */
  public function testHiddenState(): void {
    $row = $this->row(['state_data' => json_encode(['hidden' => TRUE])]);
    $state = $this->service($row)->getState('inst-1', 986);

    $this->assertTrue($state['flags']['hidden']);
    $this->assertSame('hidden', $state['flags']['visibility']);
  }

  /**
   * Missing instance hard-fails visibly.
   */
  public function testMissingInstanceHardFails(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Item instance not found: nope');
    $this->service(NULL)->getState('nope', 986);
  }

  /**
   * Missing/quarantined definition hard-fails (propagated from the authority).
   */
  public function testQuarantinedDefinitionHardFails(): void {
    $service = $this->service(
      $this->row(),
      definition_exception: new \OutOfBoundsException('definition_quarantined:item:dagger'),
    );

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('definition_quarantined:item:dagger');
    $service->getState('inst-1', 986);
  }

  /**
   * Instance with no definition id hard-fails before any substitution.
   */
  public function testEmptyDefinitionIdHardFails(): void {
    $service = $this->service($this->row(['item_id' => '']));

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('item_definition_missing');
    $service->getState('inst-1', 986);
  }

  /**
   * Archived campaign rejects with legacy_campaign_archived before assembly.
   */
  public function testArchivedCampaignRejected(): void {
    $service = $this->service($this->row(['campaign_id' => 310]), archived: TRUE);

    $this->expectException(LegacyCampaignArchivedException::class);
    $this->expectExceptionMessage('legacy_campaign_archived');
    $service->getState('inst-1', 310);
  }

  /**
   * Empty instance id hard-fails.
   */
  public function testEmptyInstanceIdHardFails(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Item instance id is required.');
    $this->service($this->row())->getState('   ', 986);
  }

  /**
   * getObjectState returns a canonical envelope with self-owner and projection.
   */
  public function testObjectStateEnvelope(): void {
    $row = $this->row([
      'location_type' => 'worn',
      'state_data' => json_encode([
        'name' => 'Temporary dagger',
        'type' => 'weapon',
        'equipped' => TRUE,
        'transient_campaign_item' => [
          'schema_version' => 'transient-campaign-item-v1',
          'source_definition' => 'spell:temporary_dagger',
          'created_at' => 1000,
          'expires_at' => 1600,
        ],
      ], JSON_THROW_ON_ERROR),
    ]);
    $service = $this->service($row);

    $envelope = $service->getObjectState(ObjectRef::create('item', 'inst-1', ['campaign_id' => 986]));
    $array = $envelope->toArray();

    $this->assertSame(1, $array['envelope_version']);
    $this->assertSame('item', $array['object_type']);
    $this->assertSame('inst-1', $array['object_id']);
    $this->assertSame(ItemStateService::class, $array['authority']['owner']);
    $this->assertSame(ItemStateService::class, $array['authority']['provider']);
    $this->assertSame(ItemStateService::AUTHORITY_SOURCE, $array['authority']['source']);
    $this->assertTrue($array['projection']['is_equipped']);
    $this->assertSame('character', $array['projection']['owner_kind']);
    $this->assertNull($array['version']);
    $this->assertArrayNotHasKey('definition_version', $array['projection']);
  }

  /**
   * The canonical owner declares the item object type.
   */
  public function testObjectTypeAndSupports(): void {
    $service = $this->service($this->row());
    $this->assertSame('item', $service->objectType());
    $this->assertTrue($service->supports('item'));
    $this->assertFalse($service->supports('inventory'));
  }

}
