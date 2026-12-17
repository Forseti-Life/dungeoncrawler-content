<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;

/**
 * Persists newly created library and campaign characters through actor authority.
 */
final class CharacterCreationService {

  public function __construct(
    private readonly Connection $database,
    private readonly AccountProxyInterface $currentUser,
    private readonly CharacterBuilder $characterBuilder,
    private readonly CharacterQuickPlayBuilder $quickPlayBuilder,
    private readonly CharacterRepository $repository,
    private readonly ActorCommandProcessor $actorCommands,
    private readonly ?InventoryManagementService $inventoryManagement = NULL,
  ) {}

  public function createCharacter(string $name, string $ancestry, string $class, array $options = []): int {
    $character_data = $this->characterBuilder->buildStoredPayload($name, $ancestry, $class, $options);
    $hot = $this->repository->extractHotColumnsFromData($character_data);
    $receipt = $this->actorCommands->createPrepared('actor.draft.create', [
      'campaign_id' => 0,
      'source_character_id' => NULL,
      'type' => 'pc',
      'role' => 'player',
      'name' => $name,
      'level' => 1,
      'ancestry' => $ancestry,
      'class' => $class,
      'hp_current' => $hot['hp_current'],
      'hp_max' => $hot['hp_max'],
      'armor_class' => $hot['armor_class'],
      'experience_points' => $hot['experience_points'],
      'position_h3' => '',
      'position_world_id' => '',
      'position_level_id' => 0,
      'character_data' => json_encode($character_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
      'default_locations' => NULL,
      'portrait' => NULL,
      'lifecycle_state' => 'ready_library',
      'status' => 1,
    ], $this->currentUser);
    $id = (int) ($receipt['actor_row_id'] ?? 0);
    if ($id <= 0) {
      throw new \UnexpectedValueException('character_create_actor_receipt_invalid');
    }

    $this->grantAncestryStartingEquipment($id, $ancestry);
    return $id;
  }

  /**
   * Reuses a recent, unpromoted character draft after a delegated retry.
   */
  public function resumeRecentCharacter(string $name, string $ancestry, string $class): ?int {
    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', 0)
      ->condition('name', $name)
      ->condition('ancestry', $ancestry)
      ->condition('class', $class)
      ->condition('lifecycle_state', ['ready_library', 'canonical_template'], 'IN')
      ->condition('status', 2, '<>')
      ->condition('changed', time() - 3600, '>')
      ->orderBy('changed', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $row === FALSE ? NULL : (int) $row;
  }

  public function createQuickPlayCampaignCharacter(int $campaign_id): int {
    if ($campaign_id <= 0 || (int) $this->currentUser->id() <= 0) {
      throw new \InvalidArgumentException('campaign_quick_play_identity_invalid');
    }

    $class_ids = array_keys(CharacterRulesCatalog::CLASSES);
    $index = random_int(0, count($class_ids) - 1);
    $class_id = $class_ids[$index];
    $profile = $this->quickPlayBuilder->buildQuickPlayCharacterProfile(
      $class_id,
      $index,
      (int) $this->currentUser->id()
    );
    if (CharacterRulesUtility::resolveAncestryCanonicalName($profile['ancestry']) === 'Dwarf') {
      $profile['options']['inventory']['carried'][] = $this->buildClanDagger();
    }
    $character_data = $this->characterBuilder->buildStoredPayload(
      $profile['name'],
      $profile['ancestry'],
      $class_id,
      $profile['options']
    );
    $hot = $this->repository->extractHotColumnsFromData($character_data);

    $transaction = $this->database->startTransaction();
    try {
      $receipt = $this->actorCommands->createPrepared('actor.draft.create', [
        'campaign_id' => $campaign_id,
        'type' => 'pc',
        'name' => $profile['name'],
        'level' => 1,
        'ancestry' => $profile['ancestry'],
        'class' => $class_id,
        'hp_current' => $hot['hp_current'],
        'hp_max' => $hot['hp_max'],
        'armor_class' => $hot['armor_class'],
        'experience_points' => $hot['experience_points'],
        'character_data' => json_encode($character_data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'status' => 1,
        'lifecycle_state' => 'campaign_runtime',
      ], $this->currentUser);
      $character_id = (int) ($receipt['actor_row_id'] ?? 0);
      if ($character_id <= 0) {
        throw new \UnexpectedValueException('campaign_quick_play_actor_receipt_invalid');
      }
      $items = new CampaignItemDefinitionStorage($this->database);
      foreach (InventoryManagementService::describeCharacterInventorySeed($character_data) as $entry) {
        $items->ensurePublished($campaign_id, (string) $entry['item']['id']);
      }
      return $character_id;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  private function grantAncestryStartingEquipment(int $character_id, string $ancestry_name): void {
    $canonical = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_name) ?: $ancestry_name;
    if ($canonical !== 'Dwarf') {
      return;
    }
    if ($this->inventoryManagement === NULL) {
      throw new \LogicException(
        'Dwarf creation requires InventoryManagementService.'
      );
    }

    $clan_dagger = $this->buildClanDagger();
    $existing = $this->inventoryManagement->getInventory((string) $character_id, 'character', 0);
    foreach ($existing as $item) {
      if (($item['id'] ?? '') === 'clan-dagger' && !empty($item['ancestry_granted'])) {
        return;
      }
    }

    $this->inventoryManagement->addItemToInventory(
      (string) $character_id,
      'character',
      $clan_dagger,
      'carried',
      1,
      0
    );
  }

  private function buildClanDagger(): array {
    return [
      'id' => 'clan-dagger',
      'name' => 'Clan Dagger',
      'item_type' => 'weapon',
      'level' => 0,
      'bulk' => 'L',
      'traits' => ['agile', 'dwarf', 'versatile S'],
      'ancestry_granted' => TRUE,
      'sell_taboo' => TRUE,
      'sell_taboo_message' => 'Selling your clan dagger is a social taboo and shameful act. This violates dwarven cultural norms and dishonors your clan. A GM must explicitly authorize this action.',
      'weapon_stats' => [
        'category' => 'simple',
        'group' => 'knife',
        'damage' => [
          'dice_count' => 1,
          'die_size' => 'd4',
          'damage_type' => 'piercing',
        ],
      ],
    ];
  }

}
