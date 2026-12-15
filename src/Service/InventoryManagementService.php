<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Manages inventory and item transfers between characters and containers.
 *
 * This service provides a comprehensive inventory management system supporting:
 * - Item transfers between characters and containers
 * - Bulk calculation and encumbrance tracking
 * - Item state preservation (equipped, worn, runes, conditions)
 * - Transfer validation and authorization
 * - Operation logging
 *
 * @see docs/dungeoncrawler/INVENTORY_MANAGEMENT_SYSTEM.md
 */
class InventoryManagementService {

  protected Connection $database;
  protected AccountProxyInterface $currentUser;
  protected CharacterStateService $characterStateService;
  protected ?CombatEffectModifierService $combatEffectModifier;

  /**
   * Item subtypes that sell at full price (CRB Ch10: gems, art objects, raw materials).
   */
  public const FULL_PRICE_SUBTYPES = ['gem', 'art_object', 'raw_material'];

  /**
   * Bulk weight mappings per PF2e spec.
   */
  private const BULK_MAP = [
    'negligible' => 0,
    'light' => 0.1,
    'L' => 0.1,
    '1' => 1,
    'medium' => 1,
  ];

  /**
   * Constructor.
   */
  public function __construct(
    Connection $database,
    AccountProxyInterface $current_user,
    CharacterStateService $character_state_service,
    ?CombatEffectModifierService $combat_effect_modifier = NULL
  ) {
    $this->database = $database;
    $this->currentUser = $current_user;
    $this->characterStateService = $character_state_service;
    $this->combatEffectModifier = $combat_effect_modifier;
  }

  /**
   * Get inventory for a character or container.
   *
   * This is the unified inventory method that pulls from dc_campaign_item_instances
   * as the source of truth, then syncs with character state JSON.
   *
   * @param string $owner_id
   *   Character ID or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param int $campaign_id
   *   Campaign ID (required for campaign instances).
   *
   * @return array
   *   Inventory array with items grouped by location.
   *
   * @throws \InvalidArgumentException
   *   If owner not found or invalid type.
   */
  public function getInventory(
    string $owner_id,
    string $owner_type = 'character',
    ?int $campaign_id = NULL
  ): array {
    if (!in_array($owner_type, ['character', 'container', 'room'])) {
      throw new \InvalidArgumentException("Invalid owner type: {$owner_type}");
    }

    // For characters, load from item instances table (source of truth)
    if ($owner_type === 'character') {
      return $this->getCharacterInventoryFromInstances($owner_id, $campaign_id);
    }

    // For containers and rooms, load from item instances table by location type.
    return $this->getContainerInventory($owner_id, $campaign_id, $owner_type);
  }

  /**
   * Initialize new room items, or retain an existing room's known instances.
   */
  public function initializeRoomItems(int $campaign_id, string $room_id, array $items, bool $new_room = FALSE): void {
    if ($campaign_id <= 0 || $room_id === '' || $items === []) {
      return;
    }

    $transaction = $this->database->startTransaction();
    try {
      $room_state = $this->database->select('dc_campaign_district_states', 'rs')
        ->fields('rs', ['fog_state'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', $room_id)
        ->forUpdate()
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (!is_array($room_state)) {
        return;
      }

      $fog_state = json_decode((string) ($room_state['fog_state'] ?? ''), TRUE);
      if (!is_array($fog_state)) {
        $fog_state = [];
      }
      if (!empty($fog_state['runtime_room_items_seeded'])) {
        return;
      }

      $existing_count = (int) $this->database->select('dc_campaign_item_instances', 'i')
        ->condition('campaign_id', $campaign_id)
        ->condition('location_type', 'room')
        ->condition('location_ref', $room_id)
        ->countQuery()
        ->execute()
        ->fetchField();
      if ($existing_count === 0) {
        if (!$new_room) {
          throw new \RuntimeException(sprintf(
            'Campaign %d room %s has an unmarked empty item inventory; initialization history is unknown.',
            $campaign_id,
            $room_id
          ));
        }
        foreach ($items as $item) {
          if (!is_array($item) || empty($item['content_id'])) {
            continue;
          }
          $state = array_replace(is_array($item['state_defaults'] ?? NULL) ? $item['state_defaults'] : [], [
            'id' => $item['content_id'],
            'content_id' => $item['content_id'],
            'name' => $item['name'] ?? 'Unknown',
            'type' => (string) ($item['type'] ?? 'collectible_item'),
            'description' => $item['description'] ?? ($item['name'] ?? ''),
            'position' => is_array($item['position'] ?? NULL) ? $item['position'] : [],
            'quest_association' => $item['quest_association'] ?? NULL,
            'tags' => is_array($item['tags'] ?? NULL) ? $item['tags'] : ['collectible', 'room'],
            '_spawn' => [
              'source' => 'room_item_backfill',
              'room_id' => $room_id,
              'content_id' => $item['content_id'],
              'placement_instance_id' => $item['instance_id'] ?? NULL,
            ],
          ]);
          (new CampaignItemDefinitionStorage($this->database))->ensurePublished($campaign_id, (string) $item['content_id']);
          $this->createItemInstance($room_id, 'room', $state, 'room', max(1, (int) ($item['quantity'] ?? 1)), $campaign_id);
        }
      }

      $fog_state['runtime_room_items_seeded'] = TRUE;
      $this->database->update('dc_campaign_district_states')
        ->fields([
          'fog_state' => json_encode($fog_state),
          'updated' => time(),
        ])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', $room_id)
        ->execute();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  // Phase 3 (Object-State Authority): the single-item current-state read that
  // previously lived here as getItemState() has been MOVED (not copied) to the
  // canonical owner ItemStateService
  // (dungeoncrawler_content.item_state). InventoryManagementService is now
  // inventory collection/write orchestration only and exposes no competing
  // single-item current-state shape. Any single-item current-state read must go
  // through the canonical owner; there is no compatibility passthrough here.

  /**
   * Get character inventory from item instances table.
   *
   * This is the source of truth for character inventory.
   *
   * @param string $character_id
   *   Character ID.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Inventory organized by location.
   */
  protected function getCharacterInventoryFromInstances(
    string $character_id,
    ?int $campaign_id = NULL
  ): array {
    $items = $this->loadCharacterInventoryInstanceRows($character_id, $campaign_id);
    if ($items === [] && $campaign_id !== NULL) {
      $materialized_count = $this->materializeCharacterInventoryInstancesFromState($character_id, $campaign_id);
      if ($materialized_count > 0) {
        $items = $this->loadCharacterInventoryInstanceRows($character_id, $campaign_id, TRUE);
      }
    }

    // Organize by location type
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

    foreach ($items as $item_row) {
      $item_data = $this->hydrateCharacterInventoryItemRow($item_row);
      $location = (string) ($item_data['location'] ?? 'carried');

      switch ($location) {
        case 'worn':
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
          break;

        case 'equipped':
          $inventory['equipped'][] = $item_data;
          break;

        case 'stashed':
          $inventory['stashed'][] = $item_data;
          break;

        case 'carried':
        default:
          $inventory['carried'][] = $item_data;
          break;
      }
    }

    // Calculate bulk and encumbrance
    $current_bulk = $this->calculateCurrentBulk($character_id, 'character', $campaign_id);
    $inventory['currency'] = $this->loadCharacterCurrency($character_id);
    $str_score = $this->loadCharacterStrengthScore($character_id);

    $inventory['totalBulk'] = $current_bulk;
    $inventory['capacity'] = $this->getInventoryCapacity($character_id, 'character');
    $inventory['encumbrance'] = $this->getEncumbranceStatus(
      $current_bulk,
      $str_score,
      $this->resolveBulkThresholdBonus($character_id, 'bulk_encumbered'),
      $this->resolveBulkThresholdBonus($character_id, 'bulk_maximum')
    );

    return CharacterEquipmentSlotHelper::normalizeInventory($inventory);
  }

  /**
   * Load raw item-instance rows for a character inventory.
   */
  protected function loadCharacterInventoryInstanceRows(
    string $character_id,
    ?int $campaign_id = NULL,
    bool $lock = FALSE
  ): array {
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('location_ref', $character_id)
      ->condition('location_type', $this->getBulkLocationTypesForOwnerType('character'), 'IN');

    if ($campaign_id !== NULL) {
      $query->condition('campaign_id', $campaign_id);
    }

    if ($lock) {
      $query->forUpdate();
    }

    return $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Describes the inventory entries used to materialize an actor's state.
   *
   * This is read-only and does not resolve or pin item definitions.
   */
  public static function describeCharacterInventorySeed(array $state): array {
    $inventory_seed = is_array($state['inventory'] ?? NULL) ? $state['inventory'] : [];
    if ($inventory_seed === [] && is_array($state['resources']['inventory'] ?? NULL)) {
      $inventory_seed = $state['resources']['inventory'];
    }
    $inventory = CharacterEquipmentSlotHelper::normalizeInventory($inventory_seed);

    $entries = [];
    $push_entry = function (?array $item, string $location) use (&$entries): void {
      if (!is_array($item) || $item === []) {
        return;
      }
      $item_id = trim((string) ($item['id'] ?? $item['item_id'] ?? ''));
      if ($item_id === '') {
        $item_name = trim((string) ($item['name'] ?? ''));
        if ($item_name !== '') {
          $item_id = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $item_name));
          $item_id = trim($item_id, '_');
          if ($item_id !== '') {
            $item['id'] = $item_id;
            $item['item_id'] = $item_id;
          }
        }
      }
      if ($item_id === '') {
        return;
      }
      if (trim((string) ($item['id'] ?? '')) === '') {
        $item['id'] = $item_id;
      }
      if (trim((string) ($item['item_id'] ?? '')) === '') {
        $item['item_id'] = $item_id;
      }
      $item_type = trim((string) ($item['item_type'] ?? $item['type'] ?? ''));
      if ($item_type === '') {
        $fingerprint = strtolower(trim((string) ($item['item_id'] ?? $item['id'] ?? '') . ' ' . (string) ($item['name'] ?? '')));
        if (str_contains($fingerprint, 'shield')) {
          $item_type = 'shield';
        }
        elseif (
          str_contains($fingerprint, 'armor')
          || str_contains($fingerprint, 'helmet')
          || str_contains($fingerprint, 'helm')
          || str_contains($fingerprint, 'mail')
          || str_contains($fingerprint, 'plate')
          || str_contains($fingerprint, 'leather')
        ) {
          $item_type = 'armor';
        }
        elseif (
          str_contains($fingerprint, 'sword')
          || str_contains($fingerprint, 'axe')
          || str_contains($fingerprint, 'mace')
          || str_contains($fingerprint, 'hammer')
          || str_contains($fingerprint, 'spear')
          || str_contains($fingerprint, 'bow')
          || str_contains($fingerprint, 'dagger')
          || str_contains($fingerprint, 'staff')
        ) {
          $item_type = 'weapon';
        }
        else {
          $item_type = 'gear';
        }
        $item['item_type'] = $item_type;
        $item['type'] = $item_type;
      }
      $entries[] = [
        'location' => $location,
        'item' => $item,
      ];
    };

    foreach (($inventory['carried'] ?? []) as $item) {
      $push_entry(is_array($item) ? $item : NULL, 'carried');
    }
    foreach (($inventory['equipped'] ?? []) as $item) {
      $push_entry(is_array($item) ? $item : NULL, 'equipped');
    }
    foreach (($inventory['stashed'] ?? []) as $item) {
      $push_entry(is_array($item) ? $item : NULL, 'stashed');
    }

    $worn = is_array($inventory['worn'] ?? NULL) ? $inventory['worn'] : [];
    foreach (($worn['weapons'] ?? []) as $item) {
      $push_entry(is_array($item) ? $item : NULL, 'worn');
    }
    foreach (($worn['accessories'] ?? []) as $item) {
      $push_entry(is_array($item) ? $item : NULL, 'worn');
    }
    $push_entry(is_array($worn['armor'] ?? NULL) ? $worn['armor'] : NULL, 'worn');
    $push_entry(is_array($worn['shield'] ?? NULL) ? $worn['shield'] : NULL, 'worn');

    if ($entries === []) {
      $equipment_source = [];
      if (is_array($state['equipment'] ?? NULL)) {
        $equipment_source = $state['equipment'];
      }
      elseif (is_array($state['npcDefinition']['equipment'] ?? NULL)) {
        $equipment_source = $state['npcDefinition']['equipment'];
      }

      foreach ($equipment_source as $equipment_item) {
        if (!is_array($equipment_item)) {
          continue;
        }
        $declared_location = strtolower(trim((string) ($equipment_item['location'] ?? '')));
        $location = match ($declared_location) {
          'worn', 'equipped' => 'worn',
          'stashed' => 'stashed',
          default => (!empty($equipment_item['equipped']) || !empty($equipment_item['worn'])) ? 'worn' : 'carried',
        };
        $push_entry($equipment_item, $location);
      }
    }

    return $entries;
  }

  /**
   * Materialize missing character-owned item instances from persisted state.
   */
  protected function materializeCharacterInventoryInstancesFromState(
    string $character_id,
    int $campaign_id
  ): int {
    $transaction = $this->database->startTransaction();
    try {
      $existing = $this->loadCharacterInventoryInstanceRows($character_id, $campaign_id, TRUE);
      if ($existing !== []) {
        return count($existing);
      }
      $state = $this->characterStateService->getState($character_id, $campaign_id);
      $entries = self::describeCharacterInventorySeed($state);
      if ($entries === []) {
        return 0;
      }
      return $this->materializePreparedCharacterInventory($character_id, $campaign_id, $entries);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Inserts validated seed entries while the actor guard is held.
   */
  private function materializePreparedCharacterInventory(string $character_id, int $campaign_id, array $entries): int {
    $prepared = [];
    foreach ($entries as $index => $entry) {
      $item = $this->normalizeIncomingItemData($entry['item'], $campaign_id);
      $this->validateItemData($item);

      $item_instance_id = trim((string) ($item['item_instance_id'] ?? ''));
      if ($item_instance_id === '') {
        $item_instance_id = sprintf(
          'bootstrap_%d_%s_%d',
          (int) $character_id,
          preg_replace('/[^a-z0-9_]+/i', '_', (string) ($item['id'] ?? 'item')),
          $index + 1
        );
      }
      $state_data = json_encode($item, JSON_THROW_ON_ERROR);
      ItemStateService::decodeStoredInstanceState([
        'item_instance_id' => $item_instance_id,
        'item_id' => $item['id'],
        'state_data' => $state_data,
      ]);
      $prepared[] = [
        'entry' => $entry,
        'item' => $item,
        'instance_id' => $item_instance_id,
        'state_data' => $state_data,
      ];
    }

    $now = time();
    $inserted = 0;
    foreach ($prepared as $prepared_item) {
      $entry = $prepared_item['entry'];
      $item = $prepared_item['item'];
      $item_instance_id = $prepared_item['instance_id'];
      $state_data = $prepared_item['state_data'];
      // A concurrent bootstrap may already have created and modified this row.
      $result = $this->database->merge('dc_campaign_item_instances')
        ->insertFields([
          'item_id' => $item['id'] ?? '',
          'location_type' => $entry['location'],
          'location_ref' => $character_id,
          'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
          'state_data' => $state_data,
          'created' => $now,
          'updated' => $now,
        ])
        ->keys([
          'campaign_id' => $campaign_id,
          'item_instance_id' => $item_instance_id,
        ])
        ->execute();
      $rows = $this->database->select('dc_campaign_item_instances', 'i')
        ->fields('i', ['campaign_id', 'item_instance_id', 'item_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('item_instance_id', $item_instance_id)
        ->range(0, 2)
        ->forUpdate()
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1 || (int) $rows[0]['campaign_id'] !== $campaign_id
        || $rows[0]['item_instance_id'] !== $item_instance_id
        || $rows[0]['item_id'] !== $item['id']) {
        throw new \UnexpectedValueException('storyline_inventory_seed_identity_conflict:' . $item_instance_id);
      }
      if ($result === Merge::STATUS_INSERT) {
        $inserted++;
      }
    }

    if ($inserted > 0) {
      \Drupal::logger('dungeoncrawler_content')->notice(
        'Materialized @count missing inventory item instances from state for character @character_id in campaign @campaign_id.',
        [
          '@count' => $inserted,
          '@character_id' => $character_id,
          '@campaign_id' => $campaign_id,
        ]
      );
    }

    return count($entries);
  }

  /**
   * Hydrate one character inventory row with canonical template metadata.
   */
  protected function hydrateCharacterInventoryItemRow(array $item_row): array {
    $state = ItemStateService::decodeStoredInstanceState($item_row);
    $location = $this->normalizeCharacterInventoryLocationType($item_row['location_type'] ?? NULL);
    $raw_item_data = [
      'id' => (string) ($item_row['item_id'] ?? ''),
      'item_id' => (string) ($item_row['item_id'] ?? ''),
      'item_instance_id' => (string) ($item_row['item_instance_id'] ?? ''),
      'quantity' => (int) ($item_row['quantity'] ?? 1),
      'location' => $location,
      ...$state,
    ];
    $item_data = $this->normalizeCapturedItem($item_row, $state, $raw_item_data)
      ?? $this->normalizeIncomingItemData($raw_item_data);
    $item_data['item_instance_id'] = (string) ($item_row['item_instance_id'] ?? '');
    $item_data['item_id'] = (string) ($item_row['item_id'] ?? ($item_data['id'] ?? ''));
    $item_data['quantity'] = (int) ($item_row['quantity'] ?? 1);
    $item_data['location'] = $location;

    return $item_data;
  }

  private function normalizeCapturedItem(array $row, array $state, array $item): ?array {
    $item_id = (string) ($row['item_id'] ?? '');
    if (is_array($state['transient_campaign_item'] ?? NULL)) {
      $item['id'] = $item_id;
      return $this->normalizeItemWithRegistryTemplate($item, NULL);
    }
    $campaign_id = (int) ($row['campaign_id'] ?? 0);
    if ($campaign_id <= 0) {
      throw new \OutOfBoundsException('campaign_item_campaign_required:' . $item_id);
    }
    $source = (new CampaignItemDefinitionStorage($this->database))->require($campaign_id, $item_id);
    // Old instance snapshots may contain fields removed from the definition.
    foreach ([
      'description', 'level', 'rarity', 'traits', 'bulk', 'hands',
      'price', 'price_gp', 'weapon_stats', 'armor_stats', 'shield_stats',
      'consumable_stats', 'container_stats', 'magic_properties',
      'inventory_metadata', 'equippable', 'equip_slot', 'worn_slot',
      'hand_slots_required', 'capacity', 'capacity_reduction', 'bulk_reduction',
    ] as $definition_field) {
      unset($item[$definition_field]);
    }
    $item['id'] = $item_id;
    $item = $this->normalizeItemWithRegistryTemplate($item, [
      'name' => (string) $source['name'],
      'schema' => CanonicalDefinitionService::decodeSnapshotRegistryPayload('item', $item_id, $source['schema_data']),
    ]);
    unset($item['source_item_version']);
    return $item;
  }

  /**
   * Normalize legacy character inventory locations to canonical carry buckets.
   */
  protected function normalizeCharacterInventoryLocationType(?string $location_type): string {
    return match (strtolower(trim((string) $location_type))) {
      '', 'character_inventory' => 'carried',
      'equipped' => 'worn',
      default => strtolower(trim((string) $location_type)),
    };
  }

  /**
   * Add item to inventory.
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param array $item
   *   Item data to add.
   * @param string $location
   *   Item location: 'carried', 'stash', 'equipped'.
   * @param int $quantity
   *   Number of items to add.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Updated inventory state.
   *
   * @throws \Exception
   *   On validation or persistence errors.
   */
  public function addItemToInventory(
    string $owner_id,
    string $owner_type,
    array $item,
    string $location = 'carried',
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    $this->validateOwner($owner_id, $owner_type);
    if ($quantity < 1) {
      throw new \InvalidArgumentException('Quantity must be at least 1');
    }

    $transaction = $this->database->startTransaction();
    try {
      $item = $this->normalizeIncomingItemData($item, $campaign_id);
      $this->validateItemData($item);
      $this->validateAddCapacity($owner_id, $owner_type, $item, $quantity, $campaign_id);

      // Persist item instance for tracking
      $item_instance_id = $this->createItemInstance(
        $owner_id,
        $owner_type,
        $item,
        $location,
        $quantity,
        $campaign_id
      );

      // Update character state
      $inventory = $this->getInventory($owner_id, $owner_type, $campaign_id);

      // Sync character state if character owner
      if ($owner_type === 'character' && $this->shouldSyncCharacterStateOwner($owner_id)) {
        $this->syncCharacterStateInventory($owner_id, $campaign_id);
      }

      // Log operation
      $this->logInventoryOperation(
        'add_item',
        $owner_id,
        $owner_type,
        $campaign_id,
        [
          'item_id' => $item['id'] ?? '',
          'item_instance_id' => $item_instance_id,
          'quantity' => $quantity,
          'location' => $location,
        ]
      );


      return [
        'success' => TRUE,
        'inventory' => $inventory,
        'item_instance_id' => $item_instance_id,
        'message' => "Added {$quantity} of '{$item['name']}' to {$owner_type}",
      ];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Remove item from inventory.
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param string $item_instance_id
   *   Item instance ID to remove.
   * @param int $quantity
   *   Number of items to remove (partial removal).
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Updated inventory state.
   *
   * @throws \Exception
   *   On validation or persistence errors.
   */
  public function removeItemFromInventory(
    string $owner_id,
    string $owner_type,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    $this->validateOwner($owner_id, $owner_type);

    if ($quantity < 1) {
      throw new \InvalidArgumentException('Remove quantity must be at least 1');
    }

    $transaction = $this->database->startTransaction();
    try {
      // Get current item
      $item = $this->database->select('dc_campaign_item_instances', 'i')
        ->fields('i')
        ->condition('item_instance_id', $item_instance_id)
        ->condition('location_ref', $owner_id);
      if ($campaign_id !== NULL) {
        $item->condition('campaign_id', $campaign_id);
      }
      $item = $item->execute()->fetchAssoc();

      if (!$item) {
        throw new \InvalidArgumentException("Item instance not found: {$item_instance_id}");
      }

      $current_qty = (int) $item['quantity'];

      if ($quantity > $current_qty) {
        throw new \InvalidArgumentException(
          "Cannot remove {$quantity} items; only {$current_qty} available"
        );
      }

      if ($quantity === $current_qty) {
        // Remove entirely
        $delete = $this->database->delete('dc_campaign_item_instances')
          ->condition('item_instance_id', $item_instance_id);
        if ($campaign_id !== NULL) {
          $delete->condition('campaign_id', $campaign_id);
        }
        $delete->execute();
      }
      else {
        // Partial removal
        $update = $this->database->update('dc_campaign_item_instances')
          ->fields(['quantity' => $current_qty - $quantity])
          ->condition('item_instance_id', $item_instance_id);
        if ($campaign_id !== NULL) {
          $update->condition('campaign_id', $campaign_id);
        }
        $update->execute();
      }

      // Sync character state if character owner
      if ($owner_type === 'character' && $this->shouldSyncCharacterStateOwner($owner_id)) {
        $this->syncCharacterStateInventory($owner_id, $campaign_id);
      }

      $inventory = $this->getInventory($owner_id, $owner_type, $campaign_id);

      // Log operation
      $this->logInventoryOperation(
        'remove_item',
        $owner_id,
        $owner_type,
        $campaign_id,
        [
          'item_instance_id' => $item_instance_id,
          'quantity_removed' => $quantity,
          'quantity_remaining' => max(0, $current_qty - $quantity),
        ]
      );


      return [
        'success' => TRUE,
        'inventory' => $inventory,
        'message' => "Removed {$quantity} items",
      ];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Attempt to sell an item from inventory, enforcing sell_taboo rules.
   *
   * If the item carries sell_taboo: true in its state data, this method
   * returns a structured taboo-block response unless $gm_override is TRUE.
   * The sell taboo check only fires here — not in removeItemFromInventory —
   * so that dropping/losing an item bypasses the taboo consequence.
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param string $item_instance_id
   *   Item instance ID to sell.
   * @param bool $gm_override
   *   When TRUE, bypasses sell_taboo and removes the item regardless.
   * @param int|null $campaign_id
   *   Campaign ID (NULL = library record, i.e., campaign_id = 0).
   *
   * @return array
   *   Operation result array. On taboo block without override:
   *   ['success' => false, 'sell_taboo' => true, 'message' => '...'].
   *   On success: same as removeItemFromInventory return value.
   */
  public function sellItem(
    string $owner_id,
    string $owner_type,
    string $item_instance_id,
    bool $gm_override = FALSE,
    ?int $campaign_id = NULL,
    string $game_phase = 'downtime'
  ): array {
    // Sell/purchase transactions are downtime-only (CRB Chapter 6).
    if (in_array($game_phase, ['encounter', 'exploration'], TRUE)) {
      return [
        'success' => FALSE,
        'error' => 'downtime_only',
        'message' => 'Selling items is only permitted during downtime (not encounter or exploration).',
      ];
    }

    $this->validateOwner($owner_id, $owner_type);

    // Load item instance to check sell_taboo flag.
    $row = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['state_data', 'item_id', 'item_instance_id', 'campaign_id'])
      ->condition('item_instance_id', $item_instance_id)
      ->condition('location_ref', $owner_id);
    if ($campaign_id !== NULL) {
      $row->condition('campaign_id', $campaign_id);
    }
    $row = $row->execute()->fetchAssoc();

    if (!$row) {
      throw new \InvalidArgumentException("Item instance not found: {$item_instance_id}");
    }

    $instance_state = ItemStateService::decodeStoredInstanceState($row);
    $state = $instance_state;
    if ((int) $row['campaign_id'] > 0) {
      $state = $this->normalizeCapturedItem($row, $state, $state);
    }
    $has_taboo = !empty($instance_state['sell_taboo']) || !empty($state['sell_taboo']);

    if ($has_taboo && !$gm_override) {
      $message = (!empty($instance_state['sell_taboo']) ? ($instance_state['sell_taboo_message'] ?? NULL) : NULL)
        ?? $state['sell_taboo_message']
        ?? 'This item has a sell taboo. A GM must authorize its sale.';
      return [
        'success' => FALSE,
        'sell_taboo' => TRUE,
        'item_id' => $row['item_id'] ?? ($state['id'] ?? $item_instance_id),
        'message' => $message,
      ];
    }

    // Taboo waived (no taboo, or GM override) — compute sell value and credit currency.
    // CRB Ch10: gems, art objects, and raw materials sell at full Price;
    // all standard items sell at half Price.
    $item_subtype = $state['subtype'] ?? ($state['item_subtype'] ?? '');
    $price_gp = isset($state['price_gp']) ? (float) $state['price_gp'] : 0.0;
    $is_full_price = in_array($item_subtype, self::FULL_PRICE_SUBTYPES, TRUE);
    $sell_value_gp = $is_full_price ? $price_gp : $price_gp / 2.0;
    $sell_value_cp = (int) round($sell_value_gp * 100);

    // Remove item first (within a transaction so currency credit is atomic).
    $transaction = $this->database->startTransaction();
    try {
      $remove_result = $this->removeItemFromInventory(
        $owner_id,
        $owner_type,
        $item_instance_id,
        1,
        $campaign_id
      );

      // Credit currency to seller (characters only; containers have no currency).
      if ($owner_type === 'character' && $sell_value_cp > 0) {
        $char_record = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', ['character_data'])
          ->condition('id', $owner_id)
          ->execute()
          ->fetchAssoc();

        if ($char_record) {
          $char_data = json_decode($char_record['character_data'] ?? '{}', TRUE) ?: [];
          $currency = $char_data['character']['equipment']['currency']
            ?? $char_data['equipment']['currency']
            ?? $char_data['currency']
            ?? ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0];
          if (!isset($currency['gp']) && isset($currency['gold'])) {
            $currency = [
              'pp' => (int) ($currency['pp'] ?? 0),
              'gp' => (int) $currency['gold'],
              'sp' => (int) ($currency['silver'] ?? 0),
              'cp' => (int) ($currency['copper'] ?? 0),
            ];
          }
          $rates = ['cp' => 1, 'sp' => 10, 'gp' => 100, 'pp' => 1000];
          $total_cp = $sell_value_cp;
          foreach ($rates as $denom => $rate) {
            $total_cp += ((int) ($currency[$denom] ?? 0)) * $rate;
          }
          $new_currency = ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0];
          foreach (['pp', 'gp', 'sp', 'cp'] as $denom) {
            $new_currency[$denom] = intdiv($total_cp, $rates[$denom]);
            $total_cp %= $rates[$denom];
          }
          if (isset($char_data['character']['equipment']['currency'])) {
            $char_data['character']['equipment']['currency'] = $new_currency;
          }
          elseif (isset($char_data['equipment']['currency'])) {
            $char_data['equipment']['currency'] = $new_currency;
          }
          else {
            $char_data['currency'] = $new_currency;
          }
          $char_data = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($char_data);
          $this->database->update('dc_campaign_characters')
            ->fields(['character_data' => json_encode($char_data)])
            ->condition('id', $owner_id)
            ->execute();
          $remove_result['currency_credited_cp'] = $sell_value_cp;
          $remove_result['sell_price_type'] = $is_full_price ? 'full' : 'half';
        }
      }
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);
    return $remove_result;
  }

  /**
   * Purchase an item for a character, enforcing economy rules.
   *
   * Rules enforced:
   * - Items with price_gp = NULL (Price "—") cannot be purchased (not_for_sale).
   * - Items with price_gp = 0 are free; no currency deducted.
   * - Purchase/sell transactions blocked during encounter or exploration phases.
   * - Negative balance prevented (returns insufficient_funds if character cannot afford).
   *
   * @param string $character_id Character ID (owner).
   * @param array $item Item data from EquipmentCatalogService::CATALOG (must include 'price_gp').
   * @param string $game_phase Current game phase: 'downtime', 'encounter', 'exploration'.
   * @param int $quantity Quantity to purchase.
   * @param int|null $campaign_id Campaign ID.
   *
   * @return array Result: ['success' => bool, 'error' => string|null, 'message' => string].
   */
  public function purchaseItem(
    string $character_id,
    array $item,
    string $game_phase = 'downtime',
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    // Purchase transactions are downtime-only (CRB Chapter 6).
    if (in_array($game_phase, ['encounter', 'exploration'], TRUE)) {
      return [
        'success' => FALSE,
        'error' => 'downtime_only',
        'message' => 'Purchasing items is only permitted during downtime.',
      ];
    }

    // Price "—" items are not for sale.
    if (!array_key_exists('price_gp', $item) || $item['price_gp'] === NULL) {
      return [
        'success' => FALSE,
        'error' => 'not_for_sale',
        'item_id' => $item['id'] ?? 'unknown',
        'message' => 'This item has no purchase price and cannot be bought.',
      ];
    }

    $price_gp = (float) $item['price_gp'];
    $total_price_cp = (int) round($price_gp * 100 * $quantity);

    // Free item (price = 0) — add without currency check.
    if ($total_price_cp === 0) {
      return $this->addItemToInventory($character_id, 'character', $item, 'carried', $quantity, $campaign_id);
    }

    $transaction = $this->database->startTransaction();
    try {
      $char_record = $this->loadCharacterDataRecord($character_id, TRUE);
      $char_data = json_decode($char_record['character_data'] ?? '{}', TRUE) ?: [];
      $runtime_state = json_decode($char_record['state_data'] ?? '{}', TRUE) ?: [];
      $currency = $this->loadCharacterCurrency($character_id, $char_data, $runtime_state);
      $total_owned_cp = $this->currencyArrayToCopper($currency);

      if ($total_owned_cp < $total_price_cp) {
        return [
          'success' => FALSE,
          'error' => 'insufficient_funds',
          'required_cp' => $total_price_cp,
          'available_cp' => $total_owned_cp,
          'message' => "Insufficient funds: need {$total_price_cp} cp, have {$total_owned_cp} cp.",
        ];
      }

      $new_currency = $this->copperToCurrencyArray($total_owned_cp - $total_price_cp);
      $this->writeCharacterCurrency($char_data, $new_currency);
      $this->writeRuntimeCurrency($runtime_state, $new_currency);
      $this->synchronizeCharacterPersistencePayloads($char_data, $runtime_state);
      $this->database->update('dc_campaign_characters')
        ->fields([
          'character_data' => json_encode($char_data),
          'state_data' => json_encode($runtime_state),
        ])
        ->condition('id', $character_id)
        ->execute();

      $result = $this->addItemToInventory($character_id, 'character', $item, 'carried', $quantity, $campaign_id);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction); // Commit on scope exit.
    return $result;
  }

  /**
   * Transfer items between two inventories.
   *
   * @param string $source_owner_id
   *   Source character/container ID.
   * @param string $source_owner_type
   *   'character' or 'container'.
   * @param string $dest_owner_id
   *   Destination character/container ID.
   * @param string $dest_owner_type
   *   'character' or 'container'.
   * @param string $item_instance_id
   *   Item instance to transfer.
   * @param int $quantity
   *   Number of items to transfer.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Transfer result with both source and dest inventories.
   *
   * @throws \Exception
   *   On validation or transfer errors.
   */
  public function transferItems(
    string $source_owner_id,
    string $source_owner_type,
    string $dest_owner_id,
    string $dest_owner_type,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    $this->validateOwner($source_owner_id, $source_owner_type);
    $this->validateOwner($dest_owner_id, $dest_owner_type);
    $this->validateTransferPermission($source_owner_id, $source_owner_type);

    if ($quantity < 1) {
      throw new \InvalidArgumentException('Transfer quantity must be at least 1');
    }

    return $this->transferItemTransaction(
      [
        'owner_id' => $source_owner_id,
        'owner_type' => $source_owner_type,
      ],
      [
        'owner_id' => $dest_owner_id,
        'owner_type' => $dest_owner_type,
        'location_type' => $this->defaultLocationTypeForOwnerType($dest_owner_type),
      ],
      $item_instance_id,
      $quantity,
      $campaign_id
    );
  }

  /**
   * Execute a campaign-scoped transfer transaction between storage objects.
   *
   * This is the authoritative transfer path for character/container/room item
   * movement. It performs pre-checks, mutation-time verification, post-write
   * verification, and audit logging within a single transaction.
   *
   * @param array $source_storage
   *   Source storage reference with keys:
   *   - owner_id: string
   *   - owner_type: character|container|room
   *   - location_type: optional explicit item location/slot
   * @param array $dest_storage
   *   Destination storage reference with keys:
   *   - owner_id: string
   *   - owner_type: character|container|room
   *   - location_type: optional explicit item location/slot
   * @param string $item_instance_id
   *   The item instance being moved.
   * @param int $quantity
   *   Quantity to move.
   * @param int|null $campaign_id
   *   Campaign scope.
   *
   * @return array
   *   Transaction result and verification snapshots.
   */
  public function transferItemTransaction(
    array $source_storage,
    array $dest_storage,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    if ($quantity < 1) {
      throw new \InvalidArgumentException('Transfer quantity must be at least 1');
    }

    $source = $this->normalizeStorageReference($source_storage, 'source');
    $dest = $this->normalizeStorageReference($dest_storage, 'destination');
    $transaction_id = uniqid('inv_tx_', TRUE);

    $this->validateOwner($source['owner_id'], $source['owner_type']);
    $this->validateOwner($dest['owner_id'], $dest['owner_type']);
    $this->validateTransferPermission($source['owner_id'], $source['owner_type']);

    $this->logInventoryOperation(
      'transfer_transaction_start',
      $source['owner_id'],
      $source['owner_type'],
      $campaign_id,
      [
        'transaction_id' => $transaction_id,
        'item_instance_id' => $item_instance_id,
        'quantity' => $quantity,
        'source' => $source,
        'destination' => $dest,
      ]
    );

    $transaction = $this->database->startTransaction();
    try {
      $source_before = $this->buildStorageSnapshot($source, $campaign_id, $item_instance_id);
      $dest_before = $this->buildStorageSnapshot($dest, $campaign_id);

      $source_item_row = $this->loadTransferItemRecord($item_instance_id, $source, $campaign_id);
      $preflight = $this->verifyTransferPreconditions($source, $dest, $source_item_row, $quantity, $campaign_id);
      if (empty($preflight['valid'])) {
        throw new \InvalidArgumentException(implode(' ', $preflight['errors'] ?? ['Transfer preflight failed.']));
      }

      $move_result = $this->applyTransferMutation($source, $dest, $source_item_row, $quantity, $campaign_id, $transaction_id);

      $source_after_mutation = $this->buildStorageSnapshot($source, $campaign_id, $item_instance_id);
      $dest_after_mutation = $this->buildStorageSnapshot($dest, $campaign_id, $move_result['moved_item_instance_id']);

      $mutation_check = $this->verifyTransferPostconditions(
        $move_result,
        $source_after_mutation,
        $dest_after_mutation,
        FALSE
      );
      if (empty($mutation_check['valid'])) {
        throw new \RuntimeException(implode(' ', $mutation_check['errors'] ?? ['Transfer verification failed after mutation.']));
      }

      if ($source['owner_type'] === 'character' && $this->shouldSyncCharacterStateOwner($source['owner_id'])) {
        $this->syncCharacterStateInventory($source['owner_id'], $campaign_id);
      }
      if ($dest['owner_type'] === 'character'
        && ($dest['owner_id'] !== $source['owner_id'] || $dest['owner_type'] !== $source['owner_type'])
        && $this->shouldSyncCharacterStateOwner($dest['owner_id'])) {
        $this->syncCharacterStateInventory($dest['owner_id'], $campaign_id);
      }

      $source_after_write = $this->buildStorageSnapshot($source, $campaign_id, $item_instance_id);
      $dest_after_write = $this->buildStorageSnapshot($dest, $campaign_id, $move_result['moved_item_instance_id']);
      $post_write_check = $this->verifyTransferPostconditions(
        $move_result,
        $source_after_write,
        $dest_after_write,
        TRUE
      );
      if (empty($post_write_check['valid'])) {
        throw new \RuntimeException(implode(' ', $post_write_check['errors'] ?? ['Transfer verification failed after write.']));
      }

      $source_inventory = $this->getInventory($source['owner_id'], $source['owner_type'], $campaign_id);
      $dest_inventory = $this->getInventory($dest['owner_id'], $dest['owner_type'], $campaign_id);

      $this->logInventoryOperation(
        'transfer_transaction_complete',
        $source['owner_id'],
        $source['owner_type'],
        $campaign_id,
        [
          'transaction_id' => $transaction_id,
          'from' => $source,
          'to' => $dest,
          'item_instance_id' => $item_instance_id,
          'moved_item_instance_id' => $move_result['moved_item_instance_id'],
          'quantity' => $quantity,
          'source_expected_quantity' => $move_result['expected_source_quantity'],
          'destination_expected_quantity' => $move_result['expected_destination_quantity'],
        ]
      );


      return [
        'success' => TRUE,
        'transaction_id' => $transaction_id,
        'source' => $source,
        'destination' => $dest,
        'verification' => [
          'source_before' => $source_before,
          'destination_before' => $dest_before,
          'source_after_mutation' => $source_after_mutation,
          'destination_after_mutation' => $dest_after_mutation,
          'source_after_write' => $source_after_write,
          'destination_after_write' => $dest_after_write,
        ],
        'source_inventory' => $source_inventory,
        'dest_inventory' => $dest_inventory,
        'moved_item_instance_id' => $move_result['moved_item_instance_id'],
        'item_id' => $move_result['item_id'] ?? '',
        'item_name' => $move_result['item_name'] ?? 'Item',
        'message' => "Transferred {$quantity} items from {$source['owner_type']} to {$dest['owner_type']}",
      ];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->logInventoryOperation(
        'transfer_transaction_failed',
        $source['owner_id'],
        $source['owner_type'],
        $campaign_id,
        [
          'transaction_id' => $transaction_id,
          'item_instance_id' => $item_instance_id,
          'quantity' => $quantity,
          'source' => $source,
          'destination' => $dest,
          'error' => $e->getMessage(),
        ]
      );
      throw $e;
    }
  }

  /**
   * Validate a transfer transaction without mutating storage.
   */
  public function validateTransferTransaction(
    array $source_storage,
    array $dest_storage,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    if ($quantity < 1) {
      return [
        'valid' => FALSE,
        'errors' => ['Transfer quantity must be at least 1.'],
      ];
    }

    try {
      $source = $this->normalizeStorageReference($source_storage, 'source');
      $dest = $this->normalizeStorageReference($dest_storage, 'destination');
      $this->validateOwner($source['owner_id'], $source['owner_type']);
      $this->validateOwner($dest['owner_id'], $dest['owner_type']);
    }
    catch (\Exception $e) {
      return [
        'valid' => FALSE,
        'errors' => [$e->getMessage()],
      ];
    }
    try {
      $source_item_row = $this->loadTransferItemRecord($item_instance_id, $source, $campaign_id);
      $preflight = $this->verifyTransferPreconditions($source, $dest, $source_item_row, $quantity, $campaign_id);
      $item_summary = $this->buildTransferItemSummary($source_item_row, $item_instance_id);

      return [
        'valid' => !empty($preflight['valid']),
        'errors' => $preflight['errors'] ?? [],
        'source' => $source,
        'destination' => $dest,
        'item' => $item_summary,
      ];
    }
    catch (\UnexpectedValueException $e) {
      throw $e;
    }
    catch (\Exception $e) {
      return [
        'valid' => FALSE,
        'errors' => [$e->getMessage()],
      ];
    }
  }

  /**
   * Consume an item from inventory without moving it elsewhere.
   */
  public function consumeItemTransaction(
    array $source_storage,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    if ($quantity < 1) {
      throw new \InvalidArgumentException('Consume quantity must be at least 1');
    }

    $source = $this->normalizeStorageReference($source_storage, 'source');
    $this->validateOwner($source['owner_id'], $source['owner_type']);
    $this->validateTransferPermission($source['owner_id'], $source['owner_type']);

    $source_item_row = $this->loadTransferItemRecord($item_instance_id, $source, $campaign_id);
    $available_quantity = (int) ($source_item_row['quantity'] ?? 0);
    if ($available_quantity < $quantity) {
      throw new \InvalidArgumentException("Cannot consume {$quantity} items; only {$available_quantity} available.");
    }

    $item_summary = $this->buildTransferItemSummary($source_item_row, $item_instance_id);
    $item_name = (string) ($item_summary['item_name'] ?? 'Item');

    $result = $this->removeItemFromInventory(
      $source['owner_id'],
      $source['owner_type'],
      $item_instance_id,
      $quantity,
      $campaign_id
    );

    $this->logInventoryOperation(
      'consume_item',
      $source['owner_id'],
      $source['owner_type'],
      $campaign_id,
      [
        'item_instance_id' => $item_instance_id,
        'item_name' => $item_name,
        'quantity' => $quantity,
      ]
    );

    return [
      'success' => !empty($result['success']),
      'source' => $source,
      'item_instance_id' => $item_instance_id,
      'item_name' => $item_name,
      'quantity' => $quantity,
      'inventory' => $result['inventory'] ?? NULL,
      'message' => "Consumed {$quantity}x {$item_name}",
    ];
  }

  /**
   * Validate inventory consumption without mutating storage.
   */
  public function validateConsumeItemTransaction(
    array $source_storage,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    if ($quantity < 1) {
      return [
        'valid' => FALSE,
        'errors' => ['Consume quantity must be at least 1.'],
      ];
    }

    try {
      $source = $this->normalizeStorageReference($source_storage, 'source');
      $this->validateOwner($source['owner_id'], $source['owner_type']);
    }
    catch (\Exception $e) {
      return [
        'valid' => FALSE,
        'errors' => [$e->getMessage()],
      ];
    }
    try {
      $source_item_row = $this->loadTransferItemRecord($item_instance_id, $source, $campaign_id);
      $available_quantity = (int) ($source_item_row['quantity'] ?? 0);
      $item_summary = $this->buildTransferItemSummary($source_item_row, $item_instance_id);

      return [
        'valid' => $available_quantity >= $quantity,
        'errors' => $available_quantity >= $quantity ? [] : ["Cannot consume {$quantity} items; only {$available_quantity} available."],
        'source' => $source,
        'item' => $item_summary,
      ];
    }
    catch (\Exception $e) {
      return [
        'valid' => FALSE,
        'errors' => [$e->getMessage()],
      ];
    }
  }

  /**
   * Validate a currency transfer without mutating character state.
   */
  public function validateTransferCurrencyTransaction(
    array $source_storage,
    array $dest_storage,
    string $denomination,
    int $amount,
    ?int $campaign_id = NULL
  ): array {
    if ($amount < 1) {
      return [
        'valid' => FALSE,
        'errors' => ['Currency transfer amount must be at least 1.'],
      ];
    }

    $denomination = strtolower($denomination);
    $rates = ['cp' => 1, 'sp' => 10, 'gp' => 100, 'pp' => 1000];
    if (!isset($rates[$denomination])) {
      return [
        'valid' => FALSE,
        'errors' => ["Unsupported currency denomination: {$denomination}."],
      ];
    }

    try {
      $source = $this->normalizeStorageReference($source_storage, 'source');
      $dest = $this->normalizeStorageReference($dest_storage, 'destination');
      if ($source['owner_type'] !== 'character' || $dest['owner_type'] !== 'character') {
        throw new \InvalidArgumentException('Currency transfers currently require character source and destination owners.');
      }

      $this->validateOwner($source['owner_id'], $source['owner_type']);
      $this->validateOwner($dest['owner_id'], $dest['owner_type']);
      $source_currency = $this->loadCharacterCurrency($source['owner_id']);
      $available_cp = $this->currencyArrayToCopper($source_currency);
      $required_cp = $amount * $rates[$denomination];

      return [
        'valid' => $available_cp >= $required_cp,
        'errors' => $available_cp >= $required_cp ? [] : ['Insufficient currency is available.'],
        'source' => $source,
        'destination' => $dest,
        'currency' => [
          'denomination' => $denomination,
          'amount' => $amount,
          'available_cp' => $available_cp,
          'required_cp' => $required_cp,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'valid' => FALSE,
        'errors' => [$e->getMessage()],
      ];
    }
  }

  /**
   * Execute an authoritative currency transfer between characters.
   */
  public function transferCurrencyTransaction(
    array $source_storage,
    array $dest_storage,
    string $denomination,
    int $amount,
    ?int $campaign_id = NULL
  ): array {
    $validation = $this->validateTransferCurrencyTransaction(
      $source_storage,
      $dest_storage,
      $denomination,
      $amount,
      $campaign_id
    );
    if (empty($validation['valid'])) {
      throw new \InvalidArgumentException(implode(' ', $validation['errors'] ?? ['Currency transfer validation failed.']));
    }

    $source = $validation['source'];
    $dest = $validation['destination'];
    $required_cp = (int) ($validation['currency']['required_cp'] ?? 0);
    $transaction_id = uniqid('currency_tx_', TRUE);

    $this->validateTransferPermission($source['owner_id'], $source['owner_type']);

    $transaction = $this->database->startTransaction();
    try {
      $source_record = $this->loadCharacterDataRecord($source['owner_id'], TRUE);
      $dest_record = $this->loadCharacterDataRecord($dest['owner_id'], TRUE);

      $source_data = json_decode($source_record['character_data'] ?? '{}', TRUE) ?: [];
      $dest_data = json_decode($dest_record['character_data'] ?? '{}', TRUE) ?: [];
      $source_state = json_decode($source_record['state_data'] ?? '{}', TRUE) ?: [];
      $dest_state = json_decode($dest_record['state_data'] ?? '{}', TRUE) ?: [];
      $source_currency = $this->loadCharacterCurrency($source['owner_id'], $source_data, $source_state);
      $dest_currency = $this->loadCharacterCurrency($dest['owner_id'], $dest_data, $dest_state);

      $source_total_cp = $this->currencyArrayToCopper($source_currency);
      if ($source_total_cp < $required_cp) {
        throw new \InvalidArgumentException('Currency transfer could not be completed because the source no longer has enough funds.');
      }

      $dest_total_cp = $this->currencyArrayToCopper($dest_currency);
      $source_updated_currency = $this->copperToCurrencyArray($source_total_cp - $required_cp);
      $dest_updated_currency = $this->copperToCurrencyArray($dest_total_cp + $required_cp);
      $this->writeCharacterCurrency($source_data, $source_updated_currency);
      $this->writeCharacterCurrency($dest_data, $dest_updated_currency);
      $this->writeRuntimeCurrency($source_state, $source_updated_currency);
      $this->writeRuntimeCurrency($dest_state, $dest_updated_currency);
      $this->synchronizeCharacterPersistencePayloads($source_data, $source_state);
      $this->synchronizeCharacterPersistencePayloads($dest_data, $dest_state);

      $this->database->update('dc_campaign_characters')
        ->fields([
          'character_data' => json_encode($source_data),
          'state_data' => json_encode($source_state),
        ])
        ->condition('id', $source['owner_id'])
        ->execute();

      $this->database->update('dc_campaign_characters')
        ->fields([
          'character_data' => json_encode($dest_data),
          'state_data' => json_encode($dest_state),
        ])
        ->condition('id', $dest['owner_id'])
        ->execute();

      $this->logInventoryOperation(
        'transfer_currency',
        $source['owner_id'],
        $source['owner_type'],
        $campaign_id,
        [
          'transaction_id' => $transaction_id,
          'destination' => $dest,
          'denomination' => $denomination,
          'amount' => $amount,
        ]
      );

      return [
        'success' => TRUE,
        'transaction_id' => $transaction_id,
        'source' => $source,
        'destination' => $dest,
        'currency' => [
          'denomination' => $denomination,
          'amount' => $amount,
          'required_cp' => $required_cp,
        ],
        'message' => "Transferred {$amount} {$denomination} from {$source['owner_id']} to {$dest['owner_id']}",
      ];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Batch transfer multiple items at once.
   *
   * More efficient than multiple individual transfers.
   *
   * @param string $source_owner_id
   *   Source character/container ID.
   * @param string $source_owner_type
   *   'character' or 'container'.
   * @param string $dest_owner_id
   *   Destination character/container ID.
   * @param string $dest_owner_type
   *   'character' or 'container'.
   * @param array $items
   *   Array of items: [['item_instance_id' => '...', 'quantity' => 1], ...]
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Batch transfer results.
   *
   * @throws \Exception
   *   On validation or transfer errors.
   */
  public function batchTransferItems(
    string $source_owner_id,
    string $source_owner_type,
    string $dest_owner_id,
    string $dest_owner_type,
    array $items,
    ?int $campaign_id = NULL
  ): array {
    $this->validateOwner($source_owner_id, $source_owner_type);
    $this->validateOwner($dest_owner_id, $dest_owner_type);
    $this->validateTransferPermission($source_owner_id, $source_owner_type);

    if (empty($items)) {
      throw new \InvalidArgumentException('No items specified for batch transfer');
    }

    try {
      $transaction = $this->database->startTransaction();

      $transferred = 0;
      $failed = [];

      foreach ($items as $item) {
        try {
          $this->transferItems(
            $source_owner_id,
            $source_owner_type,
            $dest_owner_id,
            $dest_owner_type,
            $item['item_instance_id'],
            $item['quantity'] ?? 1,
            $campaign_id
          );
          $transferred++;
        }
        catch (\Exception $e) {
          $failed[] = [
            'item_instance_id' => $item['item_instance_id'],
            'error' => $e->getMessage(),
          ];
        }
      }


      return [
        'success' => empty($failed),
        'transferred_count' => $transferred,
        'failed_count' => count($failed),
        'failed_items' => $failed,
        'message' => "Batch transfer: {$transferred} succeeded, " . count($failed) . " failed",
      ];
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Drop items into a room.
   *
   * @param string $character_id
   *   Character ID dropping items.
   * @param string $item_instance_id
   *   Item instance to drop.
   * @param string $room_id
   *   Room ID where items are dropped.
   * @param int $quantity
   *   Number to drop.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Operation result.
   *
   * @throws \Exception
   *   On errors.
   */
  public function dropItemInRoom(
    string $character_id,
    string $item_instance_id,
    string $room_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    return $this->transferItems(
      $character_id,
      'character',
      $room_id,
      'room',
      $item_instance_id,
      $quantity,
      $campaign_id
    );
  }

  /**
   * Pick up items from a room.
   *
   * @param string $character_id
   *   Character ID picking up items.
   * @param string $item_instance_id
   *   Item instance to pick up.
   * @param string $room_id
   *   Room ID where items are located.
   * @param int $quantity
   *   Number to pick up.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Operation result.
   *
   * @throws \Exception
   *   On errors.
   */
  public function pickUpItemFromRoom(
    string $character_id,
    string $item_instance_id,
    string $room_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    return $this->transferItems(
      $room_id,
      'room',
      $character_id,
      'character',
      $item_instance_id,
      $quantity,
      $campaign_id
    );
  }

  /**
   * Change item location within same owner (e.g., equip/unequip).
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param string $item_instance_id
   *   Item instance ID.
   * @param string $new_location
   *   New location: 'carried', 'equipped', 'worn', etc.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Updated inventory.
   *
   * @throws \Exception
   *   On validation errors.
   */
  public function changeItemLocation(
    string $owner_id,
    string $owner_type,
    string $item_instance_id,
    string $new_location,
    ?int $campaign_id = NULL,
    ?string $equipped_slot_key = NULL,
    mixed $equipped_slot_index = NULL,
  ): array {
    $this->validateOwner($owner_id, $owner_type);

    $transaction = NULL;
    try {
      $new_location = $this->normalizeCharacterInventoryLocationType($new_location);
      $valid_locations = ['carried', 'worn', 'stashed', 'dropped'];
      if (!in_array($new_location, $valid_locations)) {
        throw new \InvalidArgumentException("Invalid location: {$new_location}");
      }

      $transaction = $this->database->startTransaction();
      $item_query = $this->database->select('dc_campaign_item_instances', 'i')
        ->fields('i', ['id', 'campaign_id', 'item_instance_id', 'item_id', 'location_ref', 'state_data'])
        ->condition('item_instance_id', $item_instance_id)
        ->condition('location_ref', $owner_id)
        ->range(0, 2)
        ->forUpdate();
      if ($campaign_id !== NULL) {
        $item_query->condition('campaign_id', $campaign_id);
      }
      $rows = $item_query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($rows === []) {
        throw new \InvalidArgumentException("Item instance not found or not in this inventory");
      }
      if (count($rows) !== 1 || $rows[0]['item_instance_id'] !== $item_instance_id
        || $rows[0]['location_ref'] !== $owner_id) {
        throw new \UnexpectedValueException('inventory_item_instance_ambiguous:' . $item_instance_id);
      }
      $row = $rows[0];

      $state = ItemStateService::decodeStoredInstanceState($row);
      if ($new_location === 'worn') {
        $current_inventory = $owner_type === 'character' ? $this->getInventory($owner_id, $owner_type, $campaign_id) : [];
        $body_shape = is_array($current_inventory) ? ($current_inventory['bodyShape'] ?? NULL) : NULL;
        $normalized_slot_key = CharacterEquipmentSlotHelper::normalizeEquippedSlotKey($equipped_slot_key, is_string($body_shape) ? $body_shape : NULL);
        if ($equipped_slot_key !== NULL && trim($equipped_slot_key) !== '' && $normalized_slot_key === NULL) {
          throw new \InvalidArgumentException('Invalid equipped slot key');
        }
        $normalized_slot_index = CharacterEquipmentSlotHelper::normalizeEquippedSlotIndex($equipped_slot_index);
        if ($normalized_slot_key !== NULL) {
          $state['equipped_slot_key'] = $normalized_slot_key;
          if ($normalized_slot_index !== NULL) {
            $state['equipped_slot_index'] = $normalized_slot_index;
          }
          else {
            unset($state['equipped_slot_index']);
          }
        }
      }
      else {
        unset($state['equipped_slot_key'], $state['equipped_slot_index']);
      }

      $position_fields = [
        'position_world_id' => '',
        'position_level_id' => 0,
        'position_h3' => '',
      ];
      if ($new_location === 'dropped') {
        $actor = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', ['position_world_id', 'position_level_id', 'position_h3'])
          ->condition('campaign_id', (int) $row['campaign_id'])
          ->condition('instance_id', $owner_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($actor) !== 1
          || trim((string) $actor[0]['position_world_id']) === ''
          || trim((string) $actor[0]['position_h3']) === '') {
          throw new \RuntimeException(sprintf(
            'Dropped item %s cannot inherit a complete H3 location from actor %s.',
            $item_instance_id,
            $owner_id,
          ));
        }
        $position_fields = [
          'position_world_id' => (string) $actor[0]['position_world_id'],
          'position_level_id' => (int) $actor[0]['position_level_id'],
          'position_h3' => strtolower(trim((string) $actor[0]['position_h3'])),
        ];
      }

      // Update location in item instance
      $updated = $this->database->update('dc_campaign_item_instances')
        ->fields($position_fields + [
          'location_type' => $new_location,
          'state_data' => json_encode($state),
          'updated' => time(),
        ])
        ->condition('id', $row['id'])
        ->condition('campaign_id', $row['campaign_id'])
        ->condition('location_ref', $owner_id);
      $updated = $updated->execute();

      if (!$updated) {
        throw new \InvalidArgumentException("Item instance not found or not in this inventory");
      }

      // Apply STR requirement penalty when equipping/wearing armor.
      if ($owner_type === 'character' && in_array($new_location, ['worn', 'equipped'], TRUE)) {
        $this->applyArmorStrPenalty($owner_id, (int) $row['id'], (int) $row['campaign_id']);
      }

      // Sync character state if character owner
      if ($owner_type === 'character' && $this->shouldSyncCharacterStateOwner($owner_id)) {
        $this->syncCharacterStateInventory($owner_id, $campaign_id);
      }

      $inventory = $this->getInventory($owner_id, $owner_type, $campaign_id);

      // Log operation
      $this->logInventoryOperation(
        'change_location',
        $owner_id,
        $owner_type,
        $campaign_id,
        [
          'item_instance_id' => $item_instance_id,
          'new_location' => $new_location,
          'equipped_slot_key' => $equipped_slot_key,
          'equipped_slot_index' => CharacterEquipmentSlotHelper::normalizeEquippedSlotIndex($equipped_slot_index),
        ]
      );


      return [
        'success' => TRUE,
        'inventory' => $inventory,
        'message' => "Item location changed to {$new_location}",
      ];
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      $this->logInventoryOperation(
        'change_location_failed',
        $owner_id,
        $owner_type,
        $campaign_id,
        [
          'item_instance_id' => $item_instance_id,
          'new_location' => $new_location,
          'equipped_slot_key' => $equipped_slot_key,
          'equipped_slot_index' => CharacterEquipmentSlotHelper::normalizeEquippedSlotIndex($equipped_slot_index),
          'error' => $e->getMessage(),
        ]
      );
      throw $e;
    }
  }

  /**
   * Calculate Bulk contributed by coins (PF2e: 1,000 coins = 1 Bulk, floor division).
   *
   * @param int $total_coins Total coin count (all denominations summed).
   * @return int Bulk value (integer, floor division).
   */
  public static function calculateCoinBulk(int $total_coins): int {
    return (int) floor($total_coins / 1000);
  }

  /**
   * Calculate total bulk for an inventory.

   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return float
   *   Total bulk.
   */
  public function calculateCurrentBulk(
    string $owner_id,
    string $owner_type = 'character',
    ?int $campaign_id = NULL
  ): float {
    return $this->calculateCurrentBulkRecursive($owner_id, $owner_type, $campaign_id, []);
  }

  /**
   * Recursively calculate carried bulk for an owner and any nested containers.
   */
  protected function calculateCurrentBulkRecursive(
    string $owner_id,
    string $owner_type,
    ?int $campaign_id,
    array $visited
  ): float {
    $visited_key = $owner_type . ':' . $owner_id;
    if (isset($visited[$visited_key])) {
      return 0.0;
    }
    $visited[$visited_key] = TRUE;

    $items = $this->loadBulkItemRows($owner_id, $owner_type, $campaign_id);

    $total_bulk = 0.0;
    foreach ($items as $item) {
      $state = json_decode((string) ($item->state_data ?? '{}'), TRUE) ?? [];
      if (isset($item->item_id)) {
        $row = (array) $item;
        $state = ItemStateService::decodeStoredInstanceState($row);
        $state = $this->normalizeCapturedItem($row, $state, $state) ?? $state;
      }
      $qty = (int) ($item->quantity ?? 0);
      $total_bulk += $this->calculateItemBulk($state, $qty);

      if ($this->isContainer($state)) {
        $container_properties = $this->getContainerProperties($state);
        $contents_bulk = $this->calculateCurrentBulkRecursive(
          (string) ($item->item_instance_id ?? ''),
          'container',
          $campaign_id,
          $visited
        );
        $multiplied_bulk = $contents_bulk * (float) ($container_properties['capacity_reduction'] ?? 1.0);
        $effective_bulk = max(0.0, $multiplied_bulk - (float) ($container_properties['bulk_reduction'] ?? 0.0));
        $total_bulk += $effective_bulk;
      }
    }

    return $total_bulk;
  }

  /**
   * Load item rows relevant for bulk calculation.
   */
  protected function loadBulkItemRows(
    string $owner_id,
    string $owner_type,
    ?int $campaign_id = NULL
  ): array {
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['campaign_id', 'item_id', 'item_instance_id', 'state_data', 'quantity']);

    $query->condition('location_ref', $owner_id);
    $location_types = $this->getBulkLocationTypesForOwnerType($owner_type);
    if (count($location_types) === 1) {
      $query->condition('location_type', $location_types[0]);
    }
    else {
      $query->condition('location_type', $location_types, 'IN');
    }

    if ($campaign_id !== NULL) {
      $query->condition('campaign_id', $campaign_id);
    }

    return $query->execute()->fetchAll();
  }

  /**
   * Get the location types that should count for bulk for a given owner type.
   */
  protected function getBulkLocationTypesForOwnerType(string $owner_type): array {
    return match ($owner_type) {
      'character' => ['carried', 'worn', 'equipped', 'stashed', 'character_inventory'],
      'container' => ['container'],
      'room' => ['room'],
      default => [$this->ownerTypeToLocationType($owner_type)],
    };
  }

  /**
   * Apply STR requirement check penalty flag when armor is equipped/worn.
   *
   * If the character's STR score is below the armor's str_req, sets
   * str_penalty_active: true on the item instance's state_data. The check
   * penalty value is stored alongside for downstream skill-check resolution.
   * Equipping is never blocked — only the flag is applied.
   *
   * @param string $character_id
   *   Character ID.
   * @param int $item_row_id
   *   Item instance row ID just moved to worn/equipped.
   * @param int $campaign_id
   *   Campaign containing the item.
   */
  protected function applyArmorStrPenalty(string $character_id, int $item_row_id, int $campaign_id): void {
    $row = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['item_instance_id', 'item_id', 'state_data'])
      ->condition('id', $item_row_id)
      ->condition('campaign_id', $campaign_id)
      ->condition('location_ref', $character_id)
      ->forUpdate()
      ->execute()
      ->fetchAssoc();

    if (!$row) {
      throw new \UnexpectedValueException('inventory_item_instance_missing:' . $item_row_id);
    }

    $state = ItemStateService::decodeStoredInstanceState($row);
    $item = $campaign_id > 0
      ? $this->normalizeCapturedItem($row + ['campaign_id' => $campaign_id], $state, $state)
      : $state;
    $item_type = $item['type'] ?? ($item['item_type'] ?? '');
    if ($item_type !== 'armor') {
      return;
    }

    $str_req = (int) ($item['armor_stats']['str_req'] ?? 0);
    unset($state['str_penalty_active'], $state['str_penalty_check_penalty']);
    if ($str_req > 0) {
      $char_state = $this->characterStateService->getState($character_id, $campaign_id);
      $char_str = (int) ($char_state['abilities']['strength'] ?? 10);
      if ($char_str < $str_req) {
        $state['str_penalty_active'] = TRUE;
        $state['str_penalty_check_penalty'] = (int) ($item['armor_stats']['check_penalty'] ?? 0);
      }
    }

    $this->database->update('dc_campaign_item_instances')
      ->fields(['state_data' => json_encode($state), 'updated' => time()])
      ->condition('id', $item_row_id)
      ->condition('campaign_id', $campaign_id)
      ->execute();
  }

  /**
   * Get encumbrance status based on PF2E rules.
   *
   * @param float $current_bulk
   *   Current total bulk.
   * @param float $str_score
   *   Character Strength ability score.
   *
   * @return string
   *   Encumbrance status: 'unencumbered', 'encumbered', or 'immobilized'.
   */
  public function getEncumbranceStatus(
    float $current_bulk,
    float $str_score,
    float $encumbered_bonus = 0,
    float $maximum_bonus = 0
  ): string {
    $encumbered_threshold = floor($str_score / 2) + 5
      + max(0, $encumbered_bonus);
    $immobilized_threshold = $str_score + 5
      + max(0, $maximum_bonus);
    if ($current_bulk >= $immobilized_threshold) {
      return 'immobilized';
    }
    if ($current_bulk >= $encumbered_threshold) {
      return 'encumbered';
    }
    return 'unencumbered';
  }

  /**
   * Get inventory capacity for an owner.
   *
   * @param string $owner_id
   *   Character, container, or room ID.
   * @param string $owner_type
   *   'character', 'container', or 'room'.
   * @param int|null $campaign_id
   *   Campaign containing the inventory.
   *
   * @return float
   *   Maximum bulk capacity (PHP_FLOAT_MAX for rooms).
   */
  public function getInventoryCapacity(
    string $owner_id,
    string $owner_type = 'character',
    ?int $campaign_id = NULL
  ): float {
    if ($owner_type === 'character') {
      // Get character STR ability.
      $str = $this->loadCharacterStrengthScore($owner_id);
      $str_mod = floor(($str - 10) / 2);

      // PF2e base capacity = 10 + STR mod (max unencumbered bulk)
      return 10 + $str_mod + max(
        0,
        $this->resolveBulkThresholdBonus($owner_id, 'bulk_maximum')
      );
    }

    if ($owner_type === 'room') {
      // Rooms have unlimited capacity
      return PHP_FLOAT_MAX;
    }

    // For containers, get capacity from container_stats
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('item_instance_id', $owner_id);
    if ($campaign_id !== NULL && $campaign_id > 0) {
      $query->condition('campaign_id', $campaign_id);
    }
    $container = $query->execute()->fetchAssoc();

    if (!$container) {
      if ($campaign_id !== NULL && $campaign_id > 0) {
        throw new \OutOfBoundsException('campaign_container_not_found:' . $campaign_id . ':' . $owner_id);
      }
      return 10; // Default fallback
    }

    $state = ItemStateService::decodeStoredInstanceState($container);
    if ($campaign_id !== NULL && $campaign_id > 0) {
      $state = $this->normalizeCapturedItem($container, $state, $state);
    }
    
    // Check for container_stats.capacity (standard location per item.schema.json)
    if (!empty($state['container_stats']['capacity'])) {
      return (float) $state['container_stats']['capacity'];
    }
    // Generated containers may define capacity at the top level.
    if (!empty($state['capacity'])) {
      return (float) $state['capacity'];
    }
    if ($campaign_id !== NULL && $campaign_id > 0) {
      throw new \DomainException('campaign_container_capacity_missing:' . $campaign_id . ':' . $owner_id);
    }
    
    // Default capacity if not specified
    return 10.0;
  }

  private function resolveBulkThresholdBonus(
    string $owner_id,
    string $stat
  ): float {
    if ($this->combatEffectModifier === NULL) {
      return 0;
    }
    return max(0, (int) (
      $this->combatEffectModifier->resolve($owner_id, $stat)['value'] ?? 0
    ));
  }

  /**
   * Validate item data structure.
   *
   * @param array $item
   *   Item to validate.
   *
   * @throws \InvalidArgumentException
   *   If item is invalid.
   */
  protected function validateItemData(array $item): void {
    if (trim((string) ($item['id'] ?? '')) === '') {
      throw new \InvalidArgumentException('Item must have an id');
    }
    if (trim((string) ($item['name'] ?? '')) === '') {
      throw new \InvalidArgumentException('Item must have a name');
    }
    if (trim((string) ($item['item_type'] ?? $item['type'] ?? '')) === '') {
      throw new \InvalidArgumentException('Item must have a type');
    }
    if (array_key_exists('bulk', $item)) {
      $this->normalizeBulkValue($item['bulk']);
    }
    if (isset($item['traits']) && !is_array($item['traits'])) {
      throw new \InvalidArgumentException('Item traits must be an array when provided');
    }
    if (isset($item['price']) && !is_array($item['price'])) {
      throw new \InvalidArgumentException('Item price must be an array when provided');
    }
    if (isset($item['price_gp']) && !is_numeric($item['price_gp'])) {
      throw new \InvalidArgumentException('Item price_gp must be numeric when provided');
    }
    if (isset($item['container_stats']) && !is_array($item['container_stats'])) {
      throw new \InvalidArgumentException('Item container_stats must be an array when provided');
    }
    if (is_array($item['container_stats'] ?? NULL) && !isset($item['container_stats']['capacity'])) {
      throw new \InvalidArgumentException('Container items must define container_stats.capacity');
    }
    if (isset($item['container_stats']['capacity']) && (!is_numeric($item['container_stats']['capacity']) || (float) $item['container_stats']['capacity'] <= 0)) {
      throw new \InvalidArgumentException('Container capacity must be greater than 0');
    }
    if (isset($item['container_stats']['bulk_reduction']) && (!is_numeric($item['container_stats']['bulk_reduction']) || (float) $item['container_stats']['bulk_reduction'] < 0)) {
      throw new \InvalidArgumentException('Container bulk_reduction must be 0 or greater');
    }
    if (isset($item['inventory_metadata']) && !is_array($item['inventory_metadata'])) {
      throw new \InvalidArgumentException('Item inventory_metadata must be an array when provided');
    }
    if (is_array($item['inventory_metadata'] ?? NULL)) {
      $equip_slot = $item['inventory_metadata']['equip_slot'] ?? NULL;
      $valid_slots = [NULL, 'held', 'worn', 'armor', 'shield', 'accessory'];
      if (!in_array($equip_slot, $valid_slots, TRUE)) {
        throw new \InvalidArgumentException('Item inventory_metadata.equip_slot is invalid');
      }
      $hand_slots_required = $item['inventory_metadata']['hand_slots_required'] ?? NULL;
      if ($equip_slot === 'held' && $hand_slots_required !== NULL && (int) $hand_slots_required < 1) {
        throw new \InvalidArgumentException('Held items must use at least one hand slot');
      }
      $worn_slot = CharacterEquipmentSlotHelper::normalizeWornSlotName($item['inventory_metadata']['worn_slot'] ?? NULL);
      if (($item['inventory_metadata']['worn_slot'] ?? NULL) !== NULL && $worn_slot === NULL) {
        throw new \InvalidArgumentException('Item inventory_metadata.worn_slot is invalid');
      }
      if ($hand_slots_required !== NULL && (!is_numeric($hand_slots_required) || (int) $hand_slots_required < 0 || (int) $hand_slots_required > 2)) {
        throw new \InvalidArgumentException('Item inventory_metadata.hand_slots_required is invalid');
      }
      if (!empty($item['inventory_metadata']['container']) && empty($item['container_stats']['capacity'])) {
        throw new \InvalidArgumentException('Container inventory metadata requires container_stats.capacity');
      }
    }
  }

  /**
   * Normalize incoming item payloads against the canonical registry when possible.
   */
  protected function normalizeIncomingItemData(array $item, ?int $campaign_id = NULL): array {
    $item_id = trim((string) ($item['id'] ?? ''));
    if ($item_id === '') {
      return $item;
    }

    if (is_array($item['transient_campaign_item'] ?? NULL)) {
      return $this->normalizeItemWithRegistryTemplate($item, NULL);
    }

    if ($campaign_id !== NULL && $campaign_id > 0) {
      (new CampaignItemDefinitionStorage($this->database))->ensurePublished($campaign_id, $item_id);
    }

    if ($campaign_id !== NULL || array_key_exists('source_item_version', $item)) {
      $captured = $this->normalizeCapturedItem([
        'item_id' => $item_id,
        'item_instance_id' => (string) ($item['item_instance_id'] ?? ''),
        'campaign_id' => $campaign_id,
      ], $item, $item);
      if ($captured !== NULL) {
        return $captured;
      }
    }
    return $this->normalizeItemWithRegistryTemplate($item, $this->getRegistryItemTemplate($item_id));
  }

  /**
   * Normalizes against a captured source without attesting its publication.
   */
  public function normalizeStorylineInventoryItem(array $item, array $pin): array {
    $item_id = $item['id'] ?? NULL;
    if (!is_string($item_id)) {
      throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:');
    }
    return $this->normalizeItemWithRegistryTemplate($item, $this->requireStorylineInventoryItemSource($item_id, $pin));
  }

  /**
   * Validates an inventory source pin and returns its optional registry input.
   */
  public function requireStorylineInventoryItemSource(string $item_id, array $pin): ?array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if ($item_id === '' || trim($item_id) !== $item_id
      || !is_array($snapshot)
      || !in_array($snapshot['schema_version'] ?? NULL, [
        'storyline-inventory-item-source-v1',
        'storyline-inventory-item-source-v2',
      ], TRUE)
      || ($snapshot['item_id'] ?? NULL) !== $item_id
      || !array_key_exists('registry_template', $snapshot)
      || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:' . $item_id);
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_inventory_item_pin_integrity_invalid:' . $item_id);
    }
    $template = $snapshot['registry_template'];
    if ($template !== NULL && (!is_array($template) || !is_string($template['name'] ?? NULL) || !is_array($template['schema'] ?? NULL))) {
      throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:' . $item_id);
    }
    if ($snapshot['schema_version'] === 'storyline-inventory-item-source-v2') {
      if (!array_key_exists('schema_data_json', $snapshot)
        || ($template === NULL && $snapshot['schema_data_json'] !== NULL)
        || ($template !== NULL && !is_string($snapshot['schema_data_json']))) {
        throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:' . $item_id);
      }
      if ($template !== NULL) {
        try {
          $schema = CanonicalDefinitionService::decodeSnapshotRegistryPayload('item', $item_id, $snapshot['schema_data_json']);
        }
        catch (\UnexpectedValueException $exception) {
          throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:' . $item_id, 0, $exception);
        }
        if ($schema !== $template['schema']) {
          throw new \UnexpectedValueException('storyline_inventory_item_pin_invalid:' . $item_id);
        }
      }
    }
    return $template;
  }

  private function normalizeItemWithRegistryTemplate(array $item, ?array $template): array {
    $item_id = trim((string) $item['id']);
    $normalized = [];
    if ($template !== NULL) {
      $normalized = $template['schema'];
      $normalized['id'] = $item_id;
      if (empty($normalized['name'])) {
        $normalized['name'] = $template['name'];
      }
    }

    foreach ($item as $key => $value) {
      if (!array_key_exists($key, $normalized)) {
        $normalized[$key] = $value;
      }
    }

    $normalized['id'] = $item_id;
    $normalized['name'] = trim((string) ($normalized['name'] ?? $item['name'] ?? ''));

    $item_type = trim((string) ($normalized['item_type'] ?? $item['item_type'] ?? $item['type'] ?? ''));
    if ($item_type !== '') {
      $normalized['item_type'] = $item_type;
      $normalized['type'] = $item_type;
    }

    if (array_key_exists('bulk', $normalized)) {
      $normalized['bulk'] = $this->normalizeBulkStorageValue($normalized['bulk']);
    }

    if (isset($normalized['price']) && is_array($normalized['price'])) {
      $normalized['price_gp'] = $this->buildPriceGpFromPrice($normalized['price']);
    }
    elseif (isset($item['price']) && is_array($item['price'])) {
      $normalized['price'] = $item['price'];
      $normalized['price_gp'] = $this->buildPriceGpFromPrice($item['price']);
    }
    elseif (!isset($normalized['price_gp']) && isset($item['price_gp']) && is_numeric($item['price_gp'])) {
      $normalized['price_gp'] = (float) $item['price_gp'];
    }

    if (isset($normalized['traits']) && !is_array($normalized['traits'])) {
      $normalized['traits'] = [];
    }

    $normalized['inventory_metadata'] = $this->buildInventoryMetadata($normalized);

    return $normalized;
  }

  /**
   * Build normalized runtime inventory metadata for an item definition.
   */
  protected function buildInventoryMetadata(array $item): array {
    $metadata = is_array($item['inventory_metadata'] ?? NULL) ? $item['inventory_metadata'] : [];
    $item_type = strtolower(trim((string) ($item['item_type'] ?? $item['type'] ?? '')));
    $container = !empty($item['container_stats']['capacity']);
    $consumable = !empty($item['consumable_stats'])
      || in_array($item_type, ['consumable', 'potion', 'scroll', 'talisman'], TRUE);

    $equip_slot = $metadata['equip_slot'] ?? ($item['equip_slot'] ?? NULL);
    if ($equip_slot === NULL || $equip_slot === '') {
      $equip_slot = match (TRUE) {
        $item_type === 'weapon', $item_type === 'held_item', $item_type === 'wand' => 'held',
        $item_type === 'armor' => 'armor',
        $item_type === 'shield' => 'shield',
        $item_type === 'worn_item' => 'worn',
        default => NULL,
      };
    }

    $worn_slot = CharacterEquipmentSlotHelper::resolveWornSlot($item);
    if ($worn_slot !== NULL && ($equip_slot === NULL || $equip_slot === '')) {
      $equip_slot = 'worn';
    }
    if ($worn_slot === NULL && $equip_slot === 'worn') {
      $worn_slot = 'worn';
    }
    $equippable = array_key_exists('equippable', $metadata)
      ? !empty($metadata['equippable'])
      : (array_key_exists('equippable', $item) ? !empty($item['equippable']) : ($equip_slot !== NULL));
    $stackable = array_key_exists('stackable', $metadata)
      ? !empty($metadata['stackable'])
      : ($consumable || in_array($item_type, ['material'], TRUE));
    $hand_slots_required = $equip_slot === 'held'
      ? max(1, CharacterEquipmentSlotHelper::deriveHandSlotsRequired($item))
      : 0;

    return [
      'equippable' => $equippable,
      'equip_slot' => $equip_slot,
      'worn_slot' => $worn_slot,
      'hand_slots_required' => $hand_slots_required,
      'consumable' => array_key_exists('consumable', $metadata) ? !empty($metadata['consumable']) : $consumable,
      'consumes_on_use' => array_key_exists('consumes_on_use', $metadata) ? !empty($metadata['consumes_on_use']) : $consumable,
      'container' => array_key_exists('container', $metadata) ? !empty($metadata['container']) : $container,
      'stackable' => $stackable,
    ];
  }

  /**
   * Load the canonical registry template for an item when available.
   */
  protected function getRegistryItemTemplate(string $item_id): ?array {
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_registry')) {
      return NULL;
    }

    $rows = $this->loadInventoryRegistryRows($item_id);
    if ($rows === []) {
      return NULL;
    }

    $row = $rows[0];
    $schema = json_decode((string) ($row['schema_data'] ?? '{}'), TRUE);
    if (!is_array($schema)) {
      return NULL;
    }

    return [
      'name' => (string) ($row['name'] ?? ''),
      'schema' => $schema,
    ];
  }

  /**
   * Captures the current optional registry input, not a publication pin.
   */
  public function describeStorylineInventoryItemSource(string $item_id): array {
    if ($item_id === '' || trim($item_id) !== $item_id) {
      throw new \InvalidArgumentException('storyline_inventory_item_identity_invalid');
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_registry')) {
      throw new \RuntimeException('storyline_inventory_item_registry_missing');
    }
    return $this->inventoryItemSourcePin($item_id, $this->loadInventoryRegistryRows($item_id));
  }

  /**
   * Builds a source pin from exact registry rows.
   */
  private function inventoryItemSourcePin(string $item_id, array $rows): array {
    if (count($rows) > 1) {
      throw new \UnexpectedValueException('storyline_inventory_item_source_ambiguous:' . $item_id);
    }
    $row = $rows[0] ?? NULL;
    $schema_data_json = NULL;
    if ($row !== NULL) {
      if (($row['content_id'] ?? NULL) !== $item_id || ($row['content_type'] ?? NULL) !== 'item'
        || !is_string($row['name'] ?? NULL)
        || !is_string($row['schema_data'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_inventory_item_source_invalid:' . $item_id);
      }
      try {
        $schema = CanonicalDefinitionService::decodeSnapshotRegistryPayload('item', $item_id, $row['schema_data']);
      }
      catch (\UnexpectedValueException $exception) {
        throw new \UnexpectedValueException('storyline_inventory_item_source_invalid:' . $item_id, 0, $exception);
      }
      $schema_data_json = $row['schema_data'];
      $row = ['name' => $row['name'], 'schema' => $schema];
    }
    $snapshot = [
      'schema_version' => 'storyline-inventory-item-source-v2',
      'item_id' => $item_id,
      'registry_template' => $row,
      'schema_data_json' => $schema_data_json,
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Records an unchanged current registry source, without attesting publication.
   */
  public function recordCurrentStorylineInventoryItemSource(string $item_id, string $expected_hash): array {
    if ($item_id === '' || trim($item_id) !== $item_id || preg_match('/^[a-f0-9]{64}$/D', $expected_hash) !== 1) {
      throw new \InvalidArgumentException('storyline_inventory_item_source_reference_invalid');
    }
    if (!$this->database->schema()->tableExists('dc_canonical_item_source_versions')) {
      throw new \LogicException('storyline_inventory_item_source_history_unavailable');
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_registry')) {
      throw new \RuntimeException('storyline_inventory_item_registry_missing');
    }
    $transaction = $this->database->startTransaction();
    try {
      $pin = $this->inventoryItemSourcePin($item_id, $this->loadInventoryRegistryRows($item_id, TRUE));
      if ($pin['snapshot']['registry_template'] === NULL) {
        throw new \OutOfBoundsException('storyline_inventory_item_source_missing:' . $item_id);
      }
      if (!hash_equals($expected_hash, $pin['snapshot_hash'])) {
        throw new \DomainException('storyline_inventory_item_source_revision_conflict:' . $item_id);
      }
      $encoded = json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
      $existing = $this->database->select('dc_canonical_item_source_versions', 's')->fields('s')
        ->condition('source_hash', $expected_hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($existing === []) {
        $this->database->insert('dc_canonical_item_source_versions')->fields([
          'source_hash' => $expected_hash,
          'item_id' => $item_id,
          'source_data' => $encoded,
          'captured_at' => time(),
        ])->execute();
      }
      $saved = $this->describeRecordedStorylineInventoryItemSource($item_id, $expected_hash);
      $current = $this->inventoryItemSourcePin($item_id, $this->loadInventoryRegistryRows($item_id, TRUE));
      if ($saved !== $pin || $current !== $pin
        || ($existing !== [] && (count($existing) !== 1 || ($existing[0]['source_data'] ?? NULL) !== $encoded))) {
        throw new \UnexpectedValueException('storyline_inventory_item_source_history_integrity_invalid:' . $item_id . ':' . $expected_hash);
      }
      return $pin;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Loads exact recorded source history, not a publication attestation.
   */
  public function describeRecordedStorylineInventoryItemSource(string $item_id, string $hash): array {
    if ($item_id === '' || trim($item_id) !== $item_id || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
      throw new \InvalidArgumentException('storyline_inventory_item_source_reference_invalid');
    }
    if (!$this->database->schema()->tableExists('dc_canonical_item_source_versions')) {
      throw new \LogicException('storyline_inventory_item_source_history_unavailable');
    }
    $rows = $this->database->select('dc_canonical_item_source_versions', 's')->fields('s')
      ->condition('source_hash', $hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('storyline_inventory_item_source_history_missing:' . $item_id . ':' . $hash);
    }
    $row = $rows[0];
    $created = $row['captured_at'] ?? NULL;
    if (count($rows) !== 1 || ($row['source_hash'] ?? NULL) !== $hash || ($row['item_id'] ?? NULL) !== $item_id
      || !is_string($row['source_data'] ?? NULL)
      || (!is_int($created) && (!is_string($created) || preg_match('/^[1-9][0-9]*$/D', $created) !== 1
        || (string) (int) $created !== $created))
      || (int) $created <= 0 || !hash_equals($hash, hash('sha256', $row['source_data']))) {
      throw new \UnexpectedValueException('storyline_inventory_item_source_history_invalid:' . $item_id . ':' . $hash);
    }
    try {
      $snapshot = json_decode($row['source_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_inventory_item_source_history_invalid:' . $item_id . ':' . $hash, 0, $exception);
    }
    if (!is_array($snapshot) || ($snapshot['schema_version'] ?? NULL) !== 'storyline-inventory-item-source-v2') {
      throw new \UnexpectedValueException('storyline_inventory_item_source_history_invalid:' . $item_id . ':' . $hash);
    }
    $pin = ['snapshot' => $snapshot, 'snapshot_hash' => $hash];
    if ($this->requireStorylineInventoryItemSource($item_id, $pin) === NULL) {
      throw new \UnexpectedValueException('storyline_inventory_item_source_history_invalid:' . $item_id . ':' . $hash);
    }
    return $pin;
  }

  private function loadInventoryRegistryRows(string $item_id, bool $lock = FALSE): array {
    $query = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_type', 'content_id', 'name', 'schema_data'])
      ->condition('content_id', $item_id)
      ->condition('content_type', 'item')
      ->range(0, 2);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Convert bulk input into a numeric carried-weight value.
   */
  protected function normalizeBulkValue($bulk_value): float {
    if (is_int($bulk_value) || is_float($bulk_value)) {
      return (float) $bulk_value;
    }

    $bulk_key = trim((string) $bulk_value);
    if ($bulk_key === '') {
      return 0.0;
    }

    if (array_key_exists($bulk_key, self::BULK_MAP)) {
      return self::BULK_MAP[$bulk_key];
    }
    if ($bulk_key === '-') {
      return 0.0;
    }
    if (is_numeric($bulk_key)) {
      return (float) $bulk_key;
    }

    throw new \InvalidArgumentException("Invalid bulk value: {$bulk_key}");
  }

  /**
   * Normalize bulk values for persisted state data.
   */
  protected function normalizeBulkStorageValue($bulk_value): string {
    if (is_int($bulk_value) || is_float($bulk_value)) {
      return (string) $bulk_value;
    }

    $bulk_key = trim((string) $bulk_value);
    if ($bulk_key === 'light') {
      return 'L';
    }
    if ($bulk_key === 'negligible') {
      return '-';
    }

    $this->normalizeBulkValue($bulk_key);
    return $bulk_key;
  }

  /**
   * Convert nested PF2e price objects into gp-compatible floats.
   */
  protected function buildPriceGpFromPrice(array $price): float {
    return (float) ($price['gp'] ?? 0)
      + ((float) ($price['sp'] ?? 0) / 10)
      + ((float) ($price['cp'] ?? 0) / 100)
      + ((float) ($price['pp'] ?? 0) * 10);
  }

  /**
   * Validate owner exists.
   *
   * @param string $owner_id
   *   Character, container, or room ID.
   * @param string $owner_type
   *   'character', 'container', or 'room'.
   *
   * @throws \InvalidArgumentException
   *   If owner not found.
   */
  protected function validateOwner(string $owner_id, string $owner_type): void {
    if (!in_array($owner_type, ['character', 'container', 'room'], TRUE)) {
      throw new \InvalidArgumentException("Invalid owner type: {$owner_type}");
    }

    if ($owner_type === 'character') {
      $exists = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id'])
        ->condition('id', $owner_id)
        ->execute()
        ->fetchField();
      if (!$exists) {
        throw new \InvalidArgumentException("Character not found: {$owner_id}");
      }
    }
    elseif ($owner_type === 'container') {
      $exists = $this->database->select('dc_campaign_item_instances', 'i')
        ->fields('i', ['item_instance_id'])
        ->condition('item_instance_id', $owner_id)
        ->execute()
        ->fetchField();

      if (!$exists) {
        throw new \InvalidArgumentException("Container not found: {$owner_id}");
      }
    }
    elseif ($owner_type === 'room') {
      // Rooms have unlimited capacity, but verify they exist.
      $exists = $this->database->select('dc_campaign_districts', 'r')
        ->fields('r', ['room_id'])
        ->condition('room_id', $owner_id)
        ->execute()
        ->fetchField();

      if (!$exists) {
        throw new \InvalidArgumentException("Room not found: {$owner_id}");
      }
    }
  }

  /**
   * Validate transfer permissions.
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   *
   * @throws \Exception
   *   If user lacks permission.
   */
  protected function validateTransferPermission(
    string $owner_id,
    string $owner_type
  ): void {
    if ($owner_type === 'character') {
      $uid = $this->currentUser->id();
      $owner_uid = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['uid'])
        ->condition('id', $owner_id)
        ->execute()
        ->fetchField();

      if ($owner_uid && $owner_uid != $uid) {
        throw new \Exception('You do not have permission to modify this character\'s inventory');
      }
    }
  }

  /**
   * Create item instance record.
   *
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param array $item
   *   Item data.
   * @param string $location
   *   Item location.
   * @param int $quantity
   *   Item quantity.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return string
   *   Item instance ID.
   */
  protected function createItemInstance(
    string $owner_id,
    string $owner_type,
    array $item,
    string $location,
    int $quantity,
    ?int $campaign_id
  ): string {
    if ($campaign_id === NULL || $campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_item_campaign_required:' . (string) ($item['id'] ?? ''));
    }
    $item_instance_id = uniqid('item_', TRUE);
    if (array_key_exists('item_instance_id', $item)) {
      $item['item_instance_id'] = $item_instance_id;
    }
    $state_data = json_encode($item, JSON_THROW_ON_ERROR);
    ItemStateService::decodeStoredInstanceState([
      'item_instance_id' => $item_instance_id,
      'item_id' => $item['id'] ?? '',
      'state_data' => $state_data,
    ]);

    $this->database->insert('dc_campaign_item_instances')
      ->fields([
        'campaign_id' => $campaign_id,
        'item_instance_id' => $item_instance_id,
        'item_id' => $item['id'] ?? '',
        'location_type' => $location,
        'location_ref' => $owner_id,
        'quantity' => $quantity,
        'state_data' => $state_data,
        'created' => time(),
        'updated' => time(),
      ])
      ->execute();

    return $item_instance_id;
  }

  /**
   * Create a moved item instance record that preserves state metadata.
   */
  protected function createTransferredItemInstance(
    string $owner_id,
    string $location_type,
    array $source_item_row,
    int $quantity,
    ?int $campaign_id,
    string $transaction_id
  ): string {
    $campaign_id = $campaign_id ?? (int) ($source_item_row['campaign_id'] ?? 0);
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_item_campaign_required:' . (string) ($source_item_row['item_id'] ?? ''));
    }
    $item_instance_id = uniqid('item_', TRUE);
    $state = ItemStateService::decodeStoredInstanceState($source_item_row);
    if (array_key_exists('item_instance_id', $state)) {
      $state['item_instance_id'] = $item_instance_id;
    }
    $state['_transfer'] = [
      'transaction_id' => $transaction_id,
      'moved_from_instance_id' => $source_item_row['item_instance_id'] ?? '',
      'moved_at' => date('c'),
    ];

    $this->database->insert('dc_campaign_item_instances')
      ->fields([
        'campaign_id' => $campaign_id,
        'item_instance_id' => $item_instance_id,
        'item_id' => $source_item_row['item_id'],
        'location_type' => $location_type,
        'location_ref' => $owner_id,
        'quantity' => $quantity,
        'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
        'created' => time(),
        'updated' => time(),
      ])
      ->execute();

    return $item_instance_id;
  }

  /**
   * Validate that a direct item add does not exceed the destination capacity.
   */
  protected function validateAddCapacity(
    string $owner_id,
    string $owner_type,
    array $item,
    int $quantity,
    ?int $campaign_id = NULL
  ): void {
    $item_bulk = $this->calculateItemBulk($item, $quantity);
    $current_bulk = $this->calculateCurrentBulk($owner_id, $owner_type, $campaign_id);
    $capacity = $this->getInventoryCapacity($owner_id, $owner_type, $campaign_id);

    if (($current_bulk + $item_bulk) > $capacity) {
      throw new \InvalidArgumentException(
        "Cannot add item: would exceed capacity (current: {$current_bulk}, capacity: {$capacity}, item bulk: {$item_bulk})."
      );
    }
  }

  /**
   * Calculate bulk for item(s).
   *
   * @param array $item_state
   *   Item state including bulk info.
   * @param int $quantity
   *   Quantity being calculated.
   *
   * @return float
   *   Total bulk for this item quantity.
   */
  protected function calculateItemBulk(array $item_state, int $quantity = 1): float {
    return $this->normalizeBulkValue($item_state['bulk'] ?? 'light') * $quantity;
  }

  /**
   * Check if an item is a container.
   *
   * @param array $item_state
   *   Item state data.
   *
   * @return bool
   *   TRUE if item has container_stats defined.
   */
  protected function isContainer(array $item_state): bool {
    return !empty($item_state['container_stats']) && 
           !empty($item_state['container_stats']['capacity']);
  }

  /**
   * Get container properties from item state.
   *
   * @param array $item_state
   *   Item state data.
   *
   * @return array
   *   Container properties or empty array if not a container.
   */
  protected function getContainerProperties(array $item_state): array {
    if (!$this->isContainer($item_state)) {
      return [];
    }

    $stats = $item_state['container_stats'];
    return [
      'capacity' => (float) $stats['capacity'],
      'capacity_reduction' => (float) ($stats['capacity_reduction'] ?? 1.0),
      'bulk_reduction' => (float) ($stats['bulk_reduction'] ?? 0.0),
      'can_lock' => (bool) ($stats['can_lock'] ?? FALSE),
      'lock_dc' => (int) ($stats['lock_dc'] ?? 0),
      'is_locked' => (bool) ($stats['is_locked'] ?? FALSE),
      'access_time' => $stats['access_time'] ?? 'interact',
      'water_resistant' => (bool) ($stats['water_resistant'] ?? FALSE),
      'extradimensional' => (bool) ($stats['extradimensional'] ?? FALSE),
      'container_type' => $stats['container_type'] ?? 'backpack',
    ];
  }

  /**
   * Convert owner type to location type for database.
   *
   * @param string $owner_type
   *   'character', 'container', or 'room'.
   *
   * @return string
   *   Location type for database.
   */
  protected function ownerTypeToLocationType(string $owner_type): string {
    $map = [
      'character' => 'inventory',
      'container' => 'container',
      'room' => 'room',
    ];
    return $map[$owner_type] ?? 'inventory';
  }

  /**
   * Default item location for a destination owner type.
   */
  protected function defaultLocationTypeForOwnerType(string $owner_type): string {
    return match ($owner_type) {
      'character' => 'carried',
      'container' => 'container',
      'room' => 'room',
      default => 'carried',
    };
  }

  /**
   * Normalize a storage reference for transfer use.
   */
  protected function normalizeStorageReference(array $storage, string $label): array {
    $owner_id = (string) ($storage['owner_id'] ?? '');
    $owner_type = (string) ($storage['owner_type'] ?? '');
    if ($owner_id === '' || $owner_type === '') {
      throw new \InvalidArgumentException("{$label} storage must include owner_id and owner_type");
    }

    if (!in_array($owner_type, ['character', 'container', 'room'], TRUE)) {
      throw new \InvalidArgumentException("Invalid {$label} owner type: {$owner_type}");
    }

    $location_type = $storage['location_type'] ?? NULL;
    if ($location_type !== NULL && !is_string($location_type)) {
      throw new \InvalidArgumentException("{$label} location_type must be a string when provided");
    }

    if ($location_type === NULL && $label === 'destination') {
      $location_type = $this->defaultLocationTypeForOwnerType($owner_type);
    }

    return [
      'owner_id' => $owner_id,
      'owner_type' => $owner_type,
      'location_type' => $location_type,
    ];
  }

  /**
   * Build a canonical item summary payload for transfer/consume flows.
   *
   * @return array{item_instance_id: string, item_id: string, item_name: string, available_quantity: int}
   *   Item identity payload used by validation and transaction responses.
   */
  protected function buildTransferItemSummary(array $item_row, string $fallback_item_instance_id): array {
    $state = json_decode($item_row['state_data'] ?? '{}', TRUE);
    $decoded_state = is_array($state) ? $state : [];
    if ((int) ($item_row['campaign_id'] ?? 0) > 0) {
      $decoded_state = ItemStateService::decodeStoredInstanceState($item_row);
      $decoded_state = $this->normalizeCapturedItem($item_row, $decoded_state, $decoded_state);
    }
    $item_id = trim((string) ($item_row['item_id'] ?? ''));
    $item_name = trim((string) ($decoded_state['name'] ?? ''));
    if ($item_name === '') {
      $item_name = $item_id !== '' ? $item_id : 'Item';
    }

    return [
      'item_instance_id' => trim((string) ($item_row['item_instance_id'] ?? $fallback_item_instance_id)),
      'item_id' => $item_id,
      'item_name' => $item_name,
      'available_quantity' => (int) ($item_row['quantity'] ?? 0),
    ];
  }

  /**
   * Load the source item record being transferred.
   */
  protected function loadTransferItemRecord(string $item_instance_id, array $source, ?int $campaign_id = NULL): array {
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('item_instance_id', $item_instance_id)
      ->condition('location_ref', $source['owner_id']);

    if ($campaign_id !== NULL) {
      $query->condition('campaign_id', $campaign_id);
    }
    if (!empty($source['location_type'])) {
      $query->condition('location_type', $source['location_type']);
    }

    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new \InvalidArgumentException("Item instance not found in source storage: {$item_instance_id}");
    }

    return $row;
  }

  /**
   * Verify preconditions before mutating the transfer transaction.
   */
  protected function verifyTransferPreconditions(
    array $source,
    array $dest,
    array $source_item_row,
    int $quantity,
    ?int $campaign_id = NULL
  ): array {
    $errors = [];
    $source_qty = (int) ($source_item_row['quantity'] ?? 0);
    if ($source_qty < $quantity) {
      $errors[] = "Cannot transfer {$quantity} items; only {$source_qty} available.";
    }

    $item_state = ItemStateService::decodeStoredInstanceState($source_item_row);
    if ($campaign_id !== NULL && $campaign_id > 0) {
      $item_state = $this->normalizeCapturedItem($source_item_row, $item_state, $item_state);
    }
    $item_bulk = $this->calculateItemBulk($item_state, $quantity);
    $dest_capacity = $this->getInventoryCapacity($dest['owner_id'], $dest['owner_type'], $campaign_id);
    $dest_current_bulk = $this->calculateCurrentBulk($dest['owner_id'], $dest['owner_type'], $campaign_id);
    if (($dest_current_bulk + $item_bulk) > $dest_capacity) {
      $errors[] = "Transfer would exceed destination capacity (current: {$dest_current_bulk}, capacity: {$dest_capacity}, item bulk: {$item_bulk}).";
    }

    if ($dest['owner_type'] === 'character' && !in_array($dest['location_type'], ['carried', 'equipped', 'worn', 'stashed'], TRUE)) {
      $errors[] = 'Character destination location_type must be one of carried, equipped, worn, or stashed.';
    }

    if ($dest['owner_type'] !== 'character' && $dest['location_type'] !== $this->defaultLocationTypeForOwnerType($dest['owner_type'])) {
      $errors[] = "Destination {$dest['owner_type']} storage must use location_type '{$this->defaultLocationTypeForOwnerType($dest['owner_type'])}'.";
    }

    return [
      'valid' => empty($errors),
      'errors' => $errors,
    ];
  }

  /**
   * Apply the transfer mutation inside the active database transaction.
   */
  protected function applyTransferMutation(
    array $source,
    array $dest,
    array $source_item_row,
    int $quantity,
    ?int $campaign_id,
    string $transaction_id
  ): array {
    $source_qty = (int) ($source_item_row['quantity'] ?? 0);
    $source_location_type = (string) ($source_item_row['location_type'] ?? $this->defaultLocationTypeForOwnerType($source['owner_type']));
    $dest_location_type = (string) ($dest['location_type'] ?? $this->defaultLocationTypeForOwnerType($dest['owner_type']));
    $same_storage = $source['owner_id'] === $dest['owner_id'] && $source['owner_type'] === $dest['owner_type'];
    $item_name = $this->buildTransferItemSummary($source_item_row, (string) $source_item_row['item_instance_id'])['item_name'];

    $expected_source_quantity = max(0, $source_qty - $quantity);
    $moved_item_instance_id = (string) $source_item_row['item_instance_id'];

    if ($same_storage && $source_location_type === $dest_location_type) {
      return [
        'source_owner' => $source,
        'dest_owner' => $dest,
        'source_item_instance_id' => $source_item_row['item_instance_id'],
        'moved_item_instance_id' => $moved_item_instance_id,
        'expected_source_quantity' => $source_qty,
        'expected_destination_quantity' => $source_qty,
        'item_id' => $source_item_row['item_id'] ?? '',
        'item_name' => $item_name,
      ];
    }

    if ($quantity === $source_qty) {
      $update = $this->database->update('dc_campaign_item_instances')
        ->fields([
          'location_ref' => $dest['owner_id'],
          'location_type' => $dest_location_type,
          'updated' => time(),
        ])
        ->condition('item_instance_id', $source_item_row['item_instance_id']);
      if ($campaign_id !== NULL) {
        $update->condition('campaign_id', $campaign_id);
      }
      $update->execute();

      $expected_source_quantity = 0;
    }
    else {
      $update = $this->database->update('dc_campaign_item_instances')
        ->fields([
          'quantity' => $expected_source_quantity,
          'updated' => time(),
        ])
        ->condition('item_instance_id', $source_item_row['item_instance_id']);
      if ($campaign_id !== NULL) {
        $update->condition('campaign_id', $campaign_id);
      }
      $update->execute();

      $moved_item_instance_id = $this->createTransferredItemInstance(
        $dest['owner_id'],
        $dest_location_type,
        $source_item_row,
        $quantity,
        $campaign_id,
        $transaction_id
      );
    }

    return [
      'source_owner' => $source,
      'dest_owner' => $dest,
      'source_item_instance_id' => $source_item_row['item_instance_id'],
      'moved_item_instance_id' => $moved_item_instance_id,
      'expected_source_quantity' => $expected_source_quantity,
      'expected_destination_quantity' => $quantity,
      'item_id' => $source_item_row['item_id'] ?? '',
      'item_name' => $item_name,
    ];
  }

  /**
   * Verify source and destination state after transfer mutation/write.
   */
  protected function verifyTransferPostconditions(
    array $move_result,
    array $source_snapshot,
    array $dest_snapshot,
    bool $after_write
  ): array {
    $errors = [];
    $expected_source_quantity = (int) ($move_result['expected_source_quantity'] ?? 0);
    $expected_dest_quantity = (int) ($move_result['expected_destination_quantity'] ?? 0);

    if ((int) ($source_snapshot['tracked_item_quantity'] ?? 0) !== $expected_source_quantity) {
      $errors[] = $after_write
        ? 'Source storage verification failed after write.'
        : 'Source storage verification failed after mutation.';
    }

    if ((int) ($dest_snapshot['tracked_item_quantity'] ?? 0) !== $expected_dest_quantity) {
      $errors[] = $after_write
        ? 'Destination storage verification failed after write.'
        : 'Destination storage verification failed after mutation.';
    }

    return [
      'valid' => empty($errors),
      'errors' => $errors,
    ];
  }

  /**
   * Build a verification snapshot for a storage object.
   */
  protected function buildStorageSnapshot(array $storage, ?int $campaign_id = NULL, ?string $tracked_item_instance_id = NULL): array {
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['item_instance_id', 'quantity'])
      ->condition('location_ref', $storage['owner_id']);

    if ($campaign_id !== NULL) {
      $query->condition('campaign_id', $campaign_id);
    }
    if (!empty($storage['location_type']) && $storage['owner_type'] !== 'character') {
      $query->condition('location_type', $storage['location_type']);
    }

    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $total_quantity = 0;
    $tracked_quantity = 0;
    foreach ($rows as $row) {
      $row_quantity = (int) ($row['quantity'] ?? 0);
      $total_quantity += $row_quantity;
      if ($tracked_item_instance_id !== NULL && ($row['item_instance_id'] ?? '') === $tracked_item_instance_id) {
        $tracked_quantity += $row_quantity;
      }
    }

    return [
      'owner_id' => $storage['owner_id'],
      'owner_type' => $storage['owner_type'],
      'location_type' => $storage['location_type'],
      'item_rows' => count($rows),
      'total_quantity' => $total_quantity,
      'tracked_item_instance_id' => $tracked_item_instance_id,
      'tracked_item_quantity' => $tracked_quantity,
      'total_bulk' => $this->calculateCurrentBulk($storage['owner_id'], $storage['owner_type'], $campaign_id),
      'captured_at' => date('c'),
    ];
  }

  /**
   * Get items in a container.
   *
   * @param string $container_id
   *   Container ID.
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Container inventory.
   */
  protected function getContainerInventory(string $container_id, ?int $campaign_id = NULL, string $owner_type = 'container'): array {
    $location_type = $this->ownerTypeToLocationType($owner_type);
    $items = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('location_ref', $container_id)
      ->condition('location_type', $location_type);
    if ($campaign_id !== NULL) {
      $items->condition('campaign_id', $campaign_id);
    }
    $items = $items->execute()->fetchAll(\PDO::FETCH_ASSOC);

    return [
      'items' => array_map(function ($item) {
        $state = ItemStateService::decodeStoredInstanceState($item);
        if ((int) ($item['campaign_id'] ?? 0) > 0) {
          $state = $this->normalizeCapturedItem($item, $state, $state);
        }
        return [
          'item_instance_id' => $item['item_instance_id'],
          'item_id' => $item['item_id'],
          'quantity' => (int) $item['quantity'],
          'state' => $state,
        ];
      }, $items),
      'totalBulk' => $this->calculateCurrentBulk($container_id, $owner_type, $campaign_id),
    ];
  }

  /**
   * Normalize inventory response format.
   *
   * @param array $inventory
   *   Raw inventory from character state.
   *
   * @return array
   *   Normalized response.
   */
  protected function normalizeInventoryResponse(array $inventory): array {
    return [
      'worn' => $inventory['worn'] ?? [],
      'carried' => $inventory['carried'] ?? [],
      'currency' => $inventory['currency'] ?? ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0],
      'totalBulk' => (float) ($inventory['totalBulk'] ?? 0),
      'encumbrance' => $inventory['encumbrance'] ?? 'unencumbered',
    ];
  }

  /**
   * Determine whether a character record should be mirrored into state_data.
   */
  protected function shouldSyncCharacterStateOwner(string $character_id): bool {
    $record = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['uid', 'type', 'character_data', 'state_data'])
      ->condition('id', $character_id)
      ->execute()
      ->fetchAssoc();

    if (!$record) {
      return FALSE;
    }

    if ((int) ($record['uid'] ?? 0) > 0) {
      return TRUE;
    }

    $character_data = json_decode($record['character_data'] ?? '{}', TRUE) ?: [];
    $state_data = json_decode($record['state_data'] ?? '{}', TRUE) ?: [];

    return !empty($character_data['basicInfo']) || !empty($state_data['basicInfo']);
  }

  /**
   * Sync character state inventory from item instances table.
   *
   * This ensures the character state JSON matches the item instances table
   * (source of truth). Called after any inventory modification.
   *
   * @param string $character_id
   *   Character ID.
   * @param int $campaign_id
   *   Campaign ID.
   */
  protected function syncCharacterStateInventory(
    string $character_id,
    ?int $campaign_id = NULL
  ): void {
    $inventory = $this->getCharacterInventoryFromInstances($character_id, $campaign_id);
    $state = $this->characterStateService->getState($character_id, $campaign_id);

    if (!empty($state['inventory']['currency']) && is_array($state['inventory']['currency'])) {
      $inventory['currency'] = [
        'cp' => (int) ($state['inventory']['currency']['cp'] ?? 0),
        'sp' => (int) ($state['inventory']['currency']['sp'] ?? 0),
        'gp' => (int) ($state['inventory']['currency']['gp'] ?? 0),
        'pp' => (int) ($state['inventory']['currency']['pp'] ?? 0),
      ];
    }
    else {
      $inventory['currency'] = $this->loadCharacterCurrency($character_id);
    }

    $state['inventory'] = $inventory;
    $this->characterStateService->setState($character_id, $state, NULL, $campaign_id);
  }

  /**
   * Log inventory operation for audit trail.
   *
   * @param string $operation
   *   Operation type.
   * @param string $owner_id
   *   Character or container ID.
   * @param string $owner_type
   *   'character' or 'container'.
   * @param int $campaign_id
   *   Campaign ID.
   * @param array $context
   *   Operation context.
   */
  protected function logInventoryOperation(
    string $operation,
    string $owner_id,
    string $owner_type,
    ?int $campaign_id,
    array $context
  ): void {
    $this->database->insert('dc_campaign_log')
      ->fields([
        'campaign_id' => $campaign_id ?? 0,
        'log_type' => 'inventory',
        'message' => "{$owner_type}:{$owner_id} - {$operation}",
        'context' => json_encode([
          'operation' => $operation,
          'owner_id' => $owner_id,
          'owner_type' => $owner_type,
          'uid' => $this->currentUser->id(),
          'timestamp' => date('c'),
          ...($context ?? []),
        ]),
        'created' => time(),
      ])
      ->execute();
  }

  /**
   * Load the raw character_data record for a campaign character.
   */
  protected function loadCharacterDataRecord(string $character_id, bool $lock = FALSE): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['character_data', 'state_data'])
      ->condition('id', $character_id);
    if ($lock) {
      if (!$this->database->inTransaction()) {
        throw new \LogicException('storyline_actor_runtime_guard_transaction_required');
      }
      $query->forUpdate();
    }
    $record = $query->execute()->fetchAssoc();

    if (!$record) {
      throw new \InvalidArgumentException("Character not found: {$character_id}");
    }

    return $record;
  }

  /**
   * Load a character strength score with a safe fallback for NPC records.
   */
  protected function loadCharacterStrengthScore(string $character_id): float {
    try {
      $state = $this->characterStateService->getState($character_id);
      return (float) ($state['abilities']['strength'] ?? 10);
    }
    catch (\Exception) {
      return 10.0;
    }
  }

  /**
   * Load normalized currency from character_data.
   */
  protected function loadCharacterCurrency(string $character_id, ?array $character_data = NULL, ?array $runtime_state = NULL): array {
    if ($character_data === NULL) {
      $record = $this->loadCharacterDataRecord($character_id);
      $character_data = json_decode($record['character_data'] ?? '{}', TRUE) ?: [];
      $runtime_state = json_decode($record['state_data'] ?? '{}', TRUE) ?: [];
    }

    if ($runtime_state !== NULL && isset($runtime_state['inventory']['currency']) && is_array($runtime_state['inventory']['currency'])) {
      if (!isset($character_data['inventory']) || !is_array($character_data['inventory'])) {
        $character_data['inventory'] = [];
      }
      $character_data['inventory']['currency'] = $runtime_state['inventory']['currency'];
    }

    $currency = $character_data['character']['equipment']['currency']
      ?? $character_data['inventory']['currency']
      ?? $character_data['equipment']['currency']
      ?? $character_data['currency']
      ?? ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0];

    return DowntimeEconomyRules::normalizeCurrencyDenominations(
      is_array($currency) ? $currency : [],
      isset($character_data['gold']) ? (float) $character_data['gold'] : NULL
    );
  }

  /**
   * Persist normalized currency into character_data.
   */
  protected function writeCharacterCurrency(array &$character_data, array $currency): void {
    $currency = [
      'cp' => (int) ($currency['cp'] ?? 0),
      'sp' => (int) ($currency['sp'] ?? 0),
      'gp' => (int) ($currency['gp'] ?? 0),
      'pp' => (int) ($currency['pp'] ?? 0),
    ];

    if (isset($character_data['character']['equipment']['currency'])) {
      $character_data['character']['equipment']['currency'] = $currency;
    }
    elseif (isset($character_data['inventory']) && is_array($character_data['inventory'])) {
      $character_data['inventory']['currency'] = $currency;
    }
    elseif (isset($character_data['equipment']['currency'])) {
      $character_data['equipment']['currency'] = $currency;
    }
    else {
      $character_data['currency'] = $currency;
    }

    $character_data['gold'] = (int) ($currency['gp'] ?? 0);
  }

  /**
   * Keep canonical spell/feat mirrors aligned before persisting character rows.
   */
  protected function synchronizeCharacterPersistencePayloads(array &$character_data, ?array &$runtime_state = NULL): void {
    $character_data = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($character_data);
    if ($runtime_state !== NULL) {
      $runtime_state = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($runtime_state);
    }
  }

  /**
   * Persist normalized currency into runtime state.
   */
  protected function writeRuntimeCurrency(array &$runtime_state, array $currency): void {
    if (!isset($runtime_state['inventory']) || !is_array($runtime_state['inventory'])) {
      $runtime_state['inventory'] = [];
    }

    $runtime_state['inventory']['currency'] = [
      'cp' => (int) ($currency['cp'] ?? 0),
      'sp' => (int) ($currency['sp'] ?? 0),
      'gp' => (int) ($currency['gp'] ?? 0),
      'pp' => (int) ($currency['pp'] ?? 0),
    ];
  }

  /**
   * Convert normalized currency arrays to copper pieces.
   */
  protected function currencyArrayToCopper(array $currency): int {
    $rates = ['cp' => 1, 'sp' => 10, 'gp' => 100, 'pp' => 1000];
    $total_cp = 0;
    foreach ($rates as $denomination => $rate) {
      $total_cp += ((int) ($currency[$denomination] ?? 0)) * $rate;
    }
    return $total_cp;
  }

  /**
   * Convert copper pieces to normalized currency arrays.
   */
  protected function copperToCurrencyArray(int $total_cp): array {
    $remaining = max(0, $total_cp);
    $currency = ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0];

    foreach (['pp', 'gp', 'sp', 'cp'] as $denomination) {
      $rate = match ($denomination) {
        'pp' => 1000,
        'gp' => 100,
        'sp' => 10,
        default => 1,
      };
      $currency[$denomination] = intdiv($remaining, $rate);
      $remaining %= $rate;
    }

    return $currency;
  }

}
