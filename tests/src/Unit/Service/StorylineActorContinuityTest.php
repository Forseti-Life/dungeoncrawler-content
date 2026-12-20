<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\ActiveEffectStoreService;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\ActorCatalogService;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\ImpactContractService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\Validation\ActorDocumentValidator;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class StorylineActorContinuityTest extends UnitTestCase {

  public function testQuickPlayCreatesCampaignActorAndPublishedItemDefinitionsAtomically(): void {
    $db = $this->database();
    $db->schema()->dropTable('dc_campaign_content_registry');
    $db->schema()->createTable('dc_campaign_content_registry', dungeoncrawler_content_schema()['dc_campaign_content_registry']);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, version TEXT, source_file TEXT)');
    $principal = $this->createMock(AccountProxyInterface::class);
    $principal->method('id')->willReturn(9);
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $spells = $this->createMock(\Drupal\dungeoncrawler_content\Service\SpellCatalogService::class);
    $spells->method('getSpellsByTradition')->willReturn([]);
    $actor_processor = $this->storylineDetailsProcessor($db, $authorization);
    $catalog = \Drupal\dungeoncrawler_content\Service\EquipmentCatalogService::getQuickPlayEquipmentCatalog();
    foreach ($catalog as $items) {
      foreach ($items as $item) {
        $db->insert('dungeoncrawler_content_registry')->fields([
          'content_type' => 'item', 'content_id' => $item['id'], 'name' => $item['name'],
          'level' => 0, 'rarity' => 'common', 'tags' => '[]', 'schema_data' => '{}',
          'version' => '1.0.0', 'source_file' => 'items/test.json',
        ])->execute();
      }
    }
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'clan-dagger', 'name' => 'Clan Dagger',
      'level' => 0, 'rarity' => 'common', 'tags' => '[]', 'schema_data' => '{}',
      'version' => '1.0.0', 'source_file' => 'items/test.json',
    ])->execute();
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $actor_processor);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $quick_play_builder = new \Drupal\dungeoncrawler_content\Service\CharacterQuickPlayBuilder(
        spellCatalog: $spells
      );
      $profile_builder = new \ReflectionMethod($quick_play_builder, 'buildQuickPlayCharacterProfile');
      foreach (array_keys(\Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog::CLASSES) as $index => $class_id) {
        $profile = $profile_builder->invoke($quick_play_builder, $class_id, $index, 9);
        $this->assertNotEmpty($profile['options']['inventory']['carried'], $class_id);
        foreach ($profile['options']['inventory']['carried'] as $item) {
          $this->assertNotFalse($db->select('dungeoncrawler_content_registry', 'r')
            ->fields('r', ['content_id'])->condition('content_type', 'item')
            ->condition('content_id', $item['id'])->execute()->fetchField(), $class_id . ':' . $item['id']);
        }
      }
      $canonicalizer = new \Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer($db, NULL, NULL, $spells, $quick_play_builder);
      $completion = new \Drupal\dungeoncrawler_content\Service\CharacterCompletionService($canonicalizer, $quick_play_builder);
      $builder = new \Drupal\dungeoncrawler_content\Service\CharacterBuilder(NULL, $canonicalizer, $completion);
      $creation = new \Drupal\dungeoncrawler_content\Service\CharacterCreationService(
        $db,
        $principal,
        $builder,
        $quick_play_builder,
        new CharacterRepository($db, $principal),
        $actor_processor,
        $this->createMock(\Drupal\dungeoncrawler_content\Service\InventoryManagementService::class),
      );
      $id = $creation->createQuickPlayCampaignCharacter(4);
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc();
      $data = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(4, (int) $row['campaign_id']);
      $this->assertSame(9, (int) $row['uid']);
      $this->assertNull($row['source_character_id']);
      $this->assertArrayNotHasKey('quickplay_prefab', $data);
      $entries = \Drupal\dungeoncrawler_content\Service\InventoryManagementService::describeCharacterInventorySeed($data);
      $this->assertNotEmpty($entries);
      foreach ($entries as $entry) {
        $this->assertSame(1, (int) $db->select('dc_campaign_content_registry', 'r')
          ->condition('campaign_id', 4)->condition('content_type', 'item')
          ->condition('content_id', $entry['item']['id'])->countQuery()->execute()->fetchField());
      }
      $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 0)->countQuery()->execute()->fetchField());

      $db->delete('dungeoncrawler_content_registry')->condition('content_id', 'backpack')->execute();
      $db->delete('dc_campaign_content_registry')->condition('content_id', 'backpack')->execute();
      try {
        $creation->createQuickPlayCampaignCharacter(4);
        $this->fail('A missing published starter item must abort creation.');
      }
      catch (\OutOfBoundsException $exception) {
        $this->assertSame('published_item_not_found:backpack', $exception->getMessage());
      }
      $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testCampaignPcCreationRequiresMembershipAndKeepsItsScope(): void {
    $db = $this->database();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $allowed = TRUE;
    $authorization->method('canManageCampaign')->willReturnCallback(static function (int $campaign, int $uid) use (&$allowed): bool {
      return $allowed && $campaign === 4 && $uid === 9;
    });
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $fields = [
      'campaign_id' => 4, 'name' => 'Hero', 'character_data' => '{}',
      'status' => 0, 'lifecycle_state' => 'campaign_runtime',
    ];
    $allowed = FALSE;
    try {
      $processor->createPrepared('actor.draft.create', $fields, $principal);
      $this->fail('A nonmember cannot create a campaign actor.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $allowed = TRUE;
    $receipt = $processor->createPrepared('actor.draft.create', $fields, $principal);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $receipt['actor_row_id'])->execute()->fetchAssoc();
    $this->assertSame(4, (int) $row['campaign_id']);
    $this->assertSame(9, (int) $row['uid']);
    $this->assertNull($row['source_character_id']);
    $this->assertSame('campaign_runtime', $row['lifecycle_state']);
    $allowed = FALSE;
    try {
      $processor->commitPrepared((string) $row['uuid'], 0, 'actor.creation.save', [
        'campaign_id' => 4, 'name' => 'Changed',
      ], $principal);
      $this->fail('A nonmember cannot edit a campaign actor.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $allowed = TRUE;
    try {
      $processor->commitPrepared((string) $row['uuid'], 0, 'actor.creation.save', [
        'campaign_id' => 0, 'name' => 'Changed',
      ], $principal);
      $this->fail('Character creation cannot move an actor between scopes.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('actor_creation_scope_change_forbidden', $exception->getMessage());
    }
    $this->assertSame('Hero', $db->select('dc_campaign_characters', 'c')->fields('c', ['name'])->condition('id', $row['id'])->execute()->fetchField());
  }

  public function testCampaignPcInitializationKeepsOneOwnedActor(): void {
    $db = $this->database();
    $db->query('ALTER TABLE {dc_campaigns} ADD COLUMN status TEXT');
    $db->query('ALTER TABLE {dc_campaigns} ADD COLUMN changed INTEGER');
    $db->query('CREATE TABLE {dc_campaign_maps} (dungeon_id TEXT, campaign_id INTEGER, world_id TEXT, level_id INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, source_q INTEGER, source_r INTEGER, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT)');
    $db->insert('dc_campaign_maps')->fields([
      'dungeon_id' => 'district-4',
      'campaign_id' => 4,
      'world_id' => 'world',
      'level_id' => 0,
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-4',
      'room_id' => 'surface',
      'source_q' => 3,
      'source_r' => 2,
      'h3_index' => 'hex',
      'h3_resolution' => 14,
      'cell_role' => 'room_hex',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'pc-uuid', 'campaign_id' => 4, 'uid' => 9,
      'instance_id' => 'pc-instance', 'type' => 'pc', 'status' => 1,
      'lifecycle_state' => 'campaign_runtime', 'name' => 'Hero',
      'character_data' => '{"name":"Hero","hp":7}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $membership = $this->createMock(CampaignMembershipService::class);
    $fail_membership = FALSE;
    $membership->method('setCharacter')->willReturnCallback(static function (int $campaign, int $uid, int $character) use (&$fail_membership): void {
      if ($campaign !== 4 || $uid !== 9 || $character !== 40 || $fail_membership) {
        throw new \RuntimeException('campaign_member_required');
      }
    });
    $institutions = $this->createMock(InstitutionMembershipService::class);
    $resolver = new class(
      $db, $this->createMock(CharacterRepository::class), $institutions,
      $this->createMock(FollowerSubsystemService::class), $clock, $membership,
      $this->storylineDetailsProcessor($db, $authorization), $principal
    ) extends CampaignCharacterRuntimeResolverService {
      protected function resolveRuntimeLocationFields(int $campaign_id, ?array $existing_row, object $selected_character, array $launch_context = []): array {
        return ['position_q' => $launch_context['start_q'] ?? 3, 'position_r' => 2, 'position_h3' => 'hex', 'last_room_id' => 'surface', 'location_type' => 'room', 'location_ref' => 'surface'];
      }
    };
    $result = $resolver->initializeCampaignCharacter(4, 40, $principal);
    $this->assertSame('pc-instance', $result['instance_id']);
    $this->assertNull($result['source_character_id']);
    $this->assertSame(['name' => 'Hero', 'hp' => 7, 'campaignId' => '4', 'instanceId' => 'pc-instance'], json_decode($result['state_data'], TRUE));
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 0)->countQuery()->execute()->fetchField());
    $this->assertSame(123, (int) $db->select('dc_campaign_characters', 'c')->fields('c', ['joined'])->condition('id', 40)->execute()->fetchField());

    $db->update('dc_campaign_characters')->fields(['state_data' => '{"hp":2,"campaignId":"4","instanceId":"pc-instance"}'])
      ->condition('id', 40)->execute();
    $selected = (object) ['id' => 40, 'campaign_id' => 4];
    $result = $resolver->upsertRuntimeRecord(4, $selected, $selected, ['start_q' => 6]);
    $this->assertSame(2, json_decode($result['state_data'], TRUE)['hp']);
    $this->assertSame(6, (int) $result['position_q']);
    $db->update('dc_campaign_characters')->fields(['source_character_id' => 77, 'character_id' => 77])
      ->condition('id', 40)->execute();
    $selected->source_character_id = 77;
    $selected->character_id = 77;
    $result = $resolver->upsertRuntimeRecord(4, $selected, $selected);
    $this->assertSame(2, json_decode($result['state_data'], TRUE)['hp']);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 0)->countQuery()->execute()->fetchField());
    $library_reference = (object) ['id' => 77, 'campaign_id' => 0];
    $result = $resolver->upsertRuntimeRecord(4, $library_reference, $library_reference);
    $this->assertSame(40, (int) $result['id']);
    $this->assertSame(2, json_decode($result['state_data'], TRUE)['hp']);
    $this->assertSame(['name' => 'Hero', 'hp' => 7], json_decode($result['character_data'], TRUE));
    try {
      $resolver->upsertRuntimeRecord(4, (object) ['id' => 80, 'campaign_id' => 5], $library_reference);
      $this->fail('A campaign actor cannot be copied into another campaign.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_cross_campaign_copy_forbidden', $exception->getMessage());
    }

    $outsider = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $outsider->method('id')->willReturn(10);
    try {
      $resolver->initializeCampaignCharacter(4, 40, $outsider);
      $this->fail('A nonmember cannot initialize another player character.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['position_q' => 8])->condition('id', 40)->execute();
    $fail_membership = TRUE;
    try {
      $resolver->initializeCampaignCharacter(4, 40, $principal);
      $this->fail('A membership failure must roll back actor initialization.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('campaign_member_required', $exception->getMessage());
    }
    $this->assertSame(8, (int) $db->select('dc_campaign_characters', 'c')->fields('c', ['position_q'])->condition('id', 40)->execute()->fetchField());
  }

  public function testRuntimeLocationHonorsProfileTupleAndExistingRowTuple(): void {
    $db = $this->database();
    $db->query('ALTER TABLE {dc_campaigns} ADD COLUMN campaign_data TEXT');
    $db->query('CREATE TABLE {dc_campaign_maps} (dungeon_id TEXT, campaign_id INTEGER, world_id TEXT, level_id INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, source_q INTEGER, source_r INTEGER, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT)');
    $start_hex = '8e2a134892cba6f';
    $override_hex = '8e2a134892cbb00';
    $db->insert('dc_campaign_maps')->fields([
      'dungeon_id' => 'district-start', 'campaign_id' => 4, 'world_id' => 'Forseti', 'level_id' => -1,
    ])->execute();
    $db->insert('dc_campaign_maps')->fields([
      'dungeon_id' => 'district-zero', 'campaign_id' => 4, 'world_id' => 'Forseti', 'level_id' => 0,
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-start', 'room_id' => 'surface', 'source_q' => -23,
      'source_r' => 18, 'h3_index' => $start_hex, 'h3_resolution' => 14, 'cell_role' => 'room_hex',
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-zero', 'room_id' => 'surface', 'source_q' => 1,
      'source_r' => 2, 'h3_index' => $override_hex, 'h3_resolution' => 14, 'cell_role' => 'room_hex',
    ])->execute();
    $db->update('dc_campaigns')->fields([
      'campaign_data' => json_encode([
        'profile' => [
          'content_profile_id' => 'published-dungeon-v1',
          'launch_policy' => ['start_location' => [
            'world_id' => 'Forseti',
            'level_id' => -1,
            'district_id' => '8a2a134892cffff',
            'tactical_hex_id' => $start_hex,
          ]],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->condition('id', 4)->execute();
    $resolver = new CampaignCharacterRuntimeResolverService(
      $db, $this->createMock(CharacterRepository::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FollowerSubsystemService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(CampaignMembershipService::class),
    );
    $method = new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields');
    $method->setAccessible(TRUE);
    $selected = (object) ['id' => 40, 'campaign_id' => 4];

    $this->assertSame([
      'position_h3' => $start_hex,
      'position_world_id' => 'Forseti',
      'position_level_id' => -1,
    ], $method->invoke($resolver, 4, NULL, $selected));

    $this->assertSame([
      'position_h3' => $override_hex,
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ], $method->invoke($resolver, 4, [
      'position_world_id' => 'Forseti',
      'position_level_id' => '0',
      'position_h3' => $override_hex,
    ], $selected));

    $this->assertSame([
      'position_h3' => $start_hex,
      'position_world_id' => 'Forseti',
      'position_level_id' => -1,
    ], $method->invoke($resolver, 4, [
      'position_world_id' => 'Forseti',
      'position_level_id' => 'not-a-level',
      'position_h3' => $override_hex,
    ], $selected));
  }

  public function testLibraryPcCreatesOneCampaignActorThroughAuthority(): void {
    $db = $this->database();
    $db->query('ALTER TABLE {dc_campaigns} ADD COLUMN status TEXT');
    $db->query('ALTER TABLE {dc_campaigns} ADD COLUMN changed INTEGER');
    $db->query('CREATE TABLE {dc_campaign_maps} (dungeon_id TEXT, campaign_id INTEGER, world_id TEXT, level_id INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, source_q INTEGER, source_r INTEGER, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT)');
    $db->insert('dc_campaign_maps')->fields([
      'dungeon_id' => 'district-4',
      'campaign_id' => 4,
      'world_id' => 'world',
      'level_id' => 0,
    ])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-4',
      'room_id' => 'surface',
      'source_q' => 3,
      'source_r' => 2,
      'h3_index' => 'hex',
      'h3_resolution' => 14,
      'cell_role' => 'room_hex',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 77, 'uuid' => 'library-pc', 'campaign_id' => 0, 'uid' => 9,
      'instance_id' => 'library-hero', 'type' => 'pc', 'status' => 1,
      'lifecycle_state' => 'ready_library', 'name' => 'Hero',
      'character_data' => '{"name":"Hero","hp":7}', 'state_data' => '{}',
    ])->execute();
    $manager = $this->createMock(CharacterRepository::class);
    $manager->method('resolveHotColumnsForRecord')->willReturn([
      'hp_current' => 7, 'hp_max' => 7, 'armor_class' => 12, 'experience_points' => 0,
    ]);
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')
      ->willReturnCallback(static fn(array $data): array => ['character_data' => $data]);
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $membership = $this->createMock(CampaignMembershipService::class);
    $member_character_id = 0;
    $membership->method('setCharacter')->willReturnCallback(static function (int $campaign, int $uid, int $id) use (&$member_character_id): void {
      if ($campaign !== 4 || $uid !== 9) {
        throw new \RuntimeException('campaign_member_required');
      }
      $member_character_id = $id;
    });
    $resolver = new class(
      $db, $manager, $this->createMock(InstitutionMembershipService::class),
      $followers, $clock, $membership, $this->storylineDetailsProcessor($db, $authorization), $principal,
    ) extends CampaignCharacterRuntimeResolverService {
      protected function resolveRuntimeLocationFields(int $campaign_id, ?array $existing_row, object $selected_character, array $launch_context = []): array {
        return ['position_q' => 3, 'position_r' => 2, 'position_h3' => 'hex', 'position_world_id' => 'world', 'position_level_id' => 0, 'last_room_id' => 'surface', 'location_type' => 'room', 'location_ref' => 'surface'];
      }
    };
    $library = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 77)->execute()->fetchObject();
    $outsider = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $outsider->method('id')->willReturn(10);
    try {
      $resolver->upsertRuntimeRecord(4, $library, $library, [], $outsider);
      $this->fail('A nonmember cannot instantiate the library actor.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $created = $resolver->upsertRuntimeRecord(4, $library, $library);
    $this->assertNotSame(77, (int) $created['id']);
    $this->assertSame((int) $created['id'], $member_character_id);
    $this->assertSame('Hero', $created['name']);
    $db->update('dc_campaign_characters')->fields([
      'name' => 'Campaign Hero',
      'state_data' => '{"campaignId":"4","instanceId":"pc-4-77","hp":2}',
    ])->condition('id', $created['id'])->execute();
    $db->delete('dc_campaign_characters')->condition('id', 77)->execute();
    $reselected = $resolver->upsertRuntimeRecord(4, $library, $library);
    $this->assertSame((int) $created['id'], (int) $reselected['id']);
    $this->assertSame('Campaign Hero', $reselected['name']);
    $this->assertSame(2, json_decode($reselected['state_data'], TRUE)['hp']);
  }

  public function testCampaignNpcUpdatesUseActorAuthorityWithoutRevisions(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'campaign-npc', 'campaign_id' => 4, 'instance_id' => 'npc-guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'version' => 3,
      'character_data' => '{"description":"Before"}',
      'state_data' => '{"content_id":"guide","_spawn":{"room_id":"surface"}}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $member = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $member->method('id')->willReturn(9);
    $fields = [
      'name' => 'Updated', 'character_data' => '{"description":"After"}',
      'state_data' => '{"stats":{"currentHp":4}}',
    ];
    $processor->updateCampaignNpc(4, 'campaign-npc', $fields, $member);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame('Updated', $row['name']);
    $this->assertSame(3, (int) $row['version']);
    $this->assertSame('guide', json_decode($row['state_data'], TRUE)['content_id']);
    $this->assertSame(['room_id' => 'surface'], json_decode($row['state_data'], TRUE)['_spawn']);

    $outsider = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $outsider->method('id')->willReturn(10);
    try {
      $processor->updateCampaignNpc(4, 'campaign-npc', $fields, $outsider);
      $this->fail('A nonmember cannot update a campaign actor.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $fields['state_data'] = '{"content_id":"other"}';
    try {
      $processor->updateCampaignNpc(4, 'campaign-npc', $fields, $member);
      $this->fail('An NPC update cannot change its source identity.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_identity_change_forbidden:content_id', $exception->getMessage());
    }
    $this->assertSame('guide', json_decode($db->select('dc_campaign_characters', 'c')
      ->fields('c', ['state_data'])->condition('id', 40)->execute()->fetchField(), TRUE)['content_id']);
    try {
      $processor->deleteCampaignNpc(4, 'campaign-npc', $outsider);
      $this->fail('A nonmember cannot delete a campaign actor.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('id', 40)->countQuery()->execute()->fetchField());
    $admin = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $admin->method('id')->willReturn(10);
    $admin->method('hasPermission')->willReturnCallback(static fn(string $permission): bool => $permission === 'administer dungeoncrawler content');
    $fields['state_data'] = '{"stats":{"currentHp":4}}';
    $fields['name'] = 'Admin edit';
    $processor->updateCampaignNpc(4, 'campaign-npc', $fields, $admin);
    $this->assertSame('Admin edit', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', 40)->execute()->fetchField());
  }

  #[DataProvider('actorTypes')]
  public function testStorylineAddsMissingActorDetailsThroughActorAuthority(string $type): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => $type, 'lifecycle_state' => 'canonical_template', 'status' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","backstory":"Incoming","fears":"Deep water","personality":"Observant","description":"Incoming","title":"Pathfinder","motivations":"Protect the harbor","additional_attributes":{"source_fact":"Canonical","trusted_by":["sailors"],"priority":"Character"}}',
      'state_data' => '{"additional_attributes":{"priority":"State","trusted_by":["scouts"]}}',
      'default_character_data' => '{"appearance":"Incoming appearance","concept":"Source default concept","additional_attributes":{"source_default":true,"priority":"Default","trusted_by":["farmers","scouts"]}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4,
      'source_character_id' => 17, 'instance_id' => $type === 'pc' ? 'pc-4-17' : 'npc_guide',
      'name' => 'Campaign Guide', 'type' => $type, 'lifecycle_state' => $type === 'pc' ? 'campaign_runtime' : 'campaign_npc', 'status' => 1,
      'version' => 3, 'hp_current' => 0, 'hp_max' => 10,
      'character_data' => '{"backstory":"Campaign history","description":"","inventory":["key"],"metadata":{},"weight":1.0,"additional_attributes":{"source_fact":"Campaign"}}',
      'state_data' => $type === 'pc'
        ? '{"source_canonical_actor_id":"guide","stats":{"currentHp":0},"dead":true}'
        : '{"content_id":"guide","source_canonical_actor_id":"guide","stats":{"currentHp":0},"dead":true}',
      'default_character_data' => '{"appearance":"Campaign appearance"}',
    ])->execute();
    $transaction = $db->startTransaction();
    (new CanonicalActorVersionStorage($db))->record($db->select('dc_campaign_characters', 'c')
      ->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    unset($transaction);
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $processor);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $storyline = $this->storyline('guide', 'Story');
      $storyline['storyline_data']['contacts'][0]['relationship_state']['storyline_attributes'] = [
        'fears' => 'Storms',
        'bonds' => 'The harbor',
        'backstory' => 'Story history',
        'story_fact' => 'Knows the harbor',
        'trusted_by' => ['sailors', 'merchants'],
        'has_key' => TRUE,
        'favored_number' => 3,
        'unknown_fact' => NULL,
      ];
      $storyline['storyline_data']['metadata'] = [
        'actor_capture_contract' => 'published-v1',
        'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
      ];
      $realization = new StorylineRealizationService($db);
      $transaction = $db->startTransaction();
      $this->assertSame(['guide'], $realization->realizeStorylineNpcs(4, $storyline, [], [], $principal));
      $mapping = ['guide' => ['action' => 'map', 'runtime_instance_id' => $type === 'pc' ? 'pc-4-17' : 'npc_guide']];
      $this->assertSame(['guide'], $realization->realizeStorylineNpcs(4, $storyline, $mapping, [], $principal));
      unset($transaction);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame($before['state_data'], $after['state_data']);
    $this->assertSame($type, $after['type']);
    $this->assertSame(0, (int) $after['hp_current']);
    $this->assertSame(3, (int) $after['version']);
    $this->assertSame(100, (int) $after['updated']);
    $data = json_decode($after['character_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Campaign history', $data->backstory);
    $this->assertSame('', $data->description);
    $this->assertSame('Storms', $data->fears);
    $this->assertSame('The harbor', $data->bonds);
    $this->assertObjectNotHasProperty('story_fact', $data);
    $this->assertSame('Knows the harbor', $data->additional_attributes->story_fact);
    $this->assertSame(['sailors', 'merchants'], $data->additional_attributes->trusted_by);
    $this->assertSame('Campaign', $data->additional_attributes->source_fact);
    $this->assertObjectNotHasProperty('source_default', $data->additional_attributes);
    $this->assertObjectNotHasProperty('priority', $data->additional_attributes);
    $this->assertTrue($data->additional_attributes->has_key);
    $this->assertSame(3, $data->additional_attributes->favored_number);
    $this->assertNull($data->additional_attributes->unknown_fact);
    $this->assertObjectNotHasProperty('personality', $data);
    $this->assertObjectNotHasProperty('title', $data);
    $this->assertObjectNotHasProperty('motivations', $data);
    $this->assertObjectNotHasProperty('concept', $data);
    $this->assertObjectNotHasProperty('appearance', $data);
    $this->assertSame(['key'], $data->inventory);
    $this->assertInstanceOf(\stdClass::class, $data->metadata);
    $this->assertSame(1.0, $data->weight);
    $history = $db->select('dc_actor_revisions', 'r')->fields('r')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(0, $history);
  }

  public static function actorTypes(): array {
    return [['npc'], ['pc']];
  }

  public function testCampaignCommandsAndPreparedWritesDoNotVersionActor(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $actor_uuid = '00000000-0000-4000-8000-000000000123';
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => $actor_uuid, 'uid' => 9, 'campaign_id' => 4, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'version' => 3,
      'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization, FALSE);
    $command = [
      'contract_version' => 'actor-command-v1',
      'command_id' => '00000000-0000-4000-8000-000000000124',
      'target' => ['scope' => 'campaign_instance', 'actor_uuid' => $actor_uuid, 'campaign_id' => 4],
      'type' => 'actor.narrative.patch',
      'payload' => ['operations' => [['op' => 'set', 'path' => '/narrative/fears', 'value' => 'Deep water']]],
    ];
    $this->assertTrue($processor->execute($command, $principal)['committed']);
    $this->assertSame([], $processor->execute($command, $principal)['changed']);
    $receipt = $processor->commitPrepared($actor_uuid, 0, 'actor.creation.save', ['name' => 'Updated'], $principal);
    $this->assertTrue($receipt['committed']);
    $this->assertArrayNotHasKey('new_revision', $receipt);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('uuid', $actor_uuid)->execute()->fetchAssoc();
    $this->assertSame('Updated', $row['name']);
    $this->assertSame('Deep water', json_decode($row['character_data'], TRUE)['fears']);
    $this->assertSame(3, (int) $row['version']);
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  #[DataProvider('actorTypes')]
  public function testCampaignActorCreationUsesSourceOwnerAndRollsBackWithCaller(string $type): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => $type, 'status' => 1,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(8);
    $fields = [
      'campaign_id' => 4, 'instance_id' => 'guide-instance', 'source_character_id' => 17,
      'type' => $type, 'name' => 'Guide',
      'lifecycle_state' => $type === 'pc' ? 'campaign_runtime' : 'campaign_npc',
      'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
    ];
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $receipt['actor_row_id'])->execute()->fetchAssoc();
    $this->assertSame($type, $row['type']);
    $this->assertSame(8, (int) $row['uid']);
    $this->assertSame(17, (int) $row['character_id']);
    $this->assertSame(0, (int) $row['source_character_id']);
    $this->assertSame('guide', json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['source_canonical_actor_id']);
    $this->assertSame(0, (int) $row['version']);
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    try {
      $processor->createPrepared('actor.campaign.instantiate', $fields, $principal);
      $this->fail('A duplicate campaign instance must fail.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('actor_campaign_instance_exists:guide-instance', $exception->getMessage());
    }
    $different = $fields;
    $different['instance_id'] = 'another-guide';
    try {
      $processor->createPrepared('actor.campaign.instantiate', $different, $principal);
      $this->fail('A different instance ID must not duplicate the same source.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('actor_campaign_source_instance_exists:guide', $exception->getMessage());
    }
    $different['state_data'] = '{"content_id":"other","_campaign_identity":{"explicit_clone":true}}';
    try {
      $processor->createPrepared('actor.campaign.instantiate', $different, $principal);
      $this->fail('A clone cannot claim a different canonical source.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('actor_campaign_source_identity_conflict:another-guide', $exception->getMessage());
    }
    $different['state_data'] = '{"_campaign_identity":{"explicit_clone":true}}';
    $clone = $processor->createPrepared('actor.campaign.instantiate', $different, $principal);
    $this->assertNotSame($receipt['actor_row_id'], $clone['actor_row_id']);
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testCampaignActorCreationRequiresCampaignAuthorization(): void {
    $db = $this->database();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(FALSE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $transaction = $db->startTransaction();
    try {
      $processor->createPrepared('actor.campaign.instantiate', [
        'campaign_id' => 4, 'instance_id' => 'guide', 'type' => 'npc', 'name' => 'Guide',
      ], $principal);
      $this->fail('An unauthorized campaign actor must not be created.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->countQuery()->execute()->fetchField());
  }

  public function testNewActorReceivesContactAttributesThroughActorAuthority(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"canonical_actor_version":"1.0.0","additional_attributes":{"fact":"Canonical"}}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $permitted = TRUE;
    $authorization->method('canManageCampaign')->willReturnCallback(static function () use (&$permitted): bool {
      return $permitted;
    });
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $this->storylineDetailsProcessor($db, $authorization));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $storyline = $this->storyline('guide', 'Guide');
      $storyline['storyline_data']['contacts'][0]['relationship_state']['storyline_attributes'] = [
        'fact' => 'Story', 'clues' => ['river'], 'fears' => 'Storms',
      ];
      $service = new StorylineRealizationService($db);
      $transaction = $db->startTransaction();
      $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline, [], [], $principal));
      $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline, [], [], $principal));
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 4)->execute()->fetchAssoc();
      $character = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(['fact' => 'Canonical', 'clues' => ['river']], $character['additional_attributes']);
      $this->assertSame('Storms', $character['fears']);
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
      $transaction->rollBack();
      unset($transaction);
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 4')->fetchField());
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
      $permitted = FALSE;
      $transaction = $db->startTransaction();
      try {
        $service->realizeStorylineNpcs(4, $storyline, [], [], $principal);
        $this->fail('Unauthorized additions must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('actor_not_found', $exception->getMessage());
        $transaction->rollBack();
      }
      unset($transaction);
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 4')->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testMalformedCanonicalAttributesDoNotAffectReusedActor(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'character_data' => '{"additional_attributes":[]}',
      'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'character_data' => '{}',
      'state_data' => '{"content_id":"guide"}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $transaction = $db->startTransaction();
    $this->assertSame(['guide'], (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
  }

  public function testStorylineAttributesPreserveCurrentValuesIncludingLists(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc',
      'lifecycle_state' => 'campaign_npc', 'status' => 1, 'version' => 3,
      'character_data' => '{"age":"Old","additional_attributes":{"fact":"Campaign","tags":["old"]}}',
      'default_character_data' => '{"additional_attributes":{"inherited":"Original","unchanged":false}}',
      'state_data' => '{"additional_attributes":{"fact":"Current","tags":["current"],"unknown":null},"hp":0}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $attributes = [
      'fact' => 'Story',
      'tags' => ['current', 'new'],
      'unknown' => 'Now known',
      'inherited' => 'Replacement',
      'age' => 42,
      '0' => 'numeric key',
    ];
    $transaction = $db->startTransaction();
    $processor->addStorylineDetails(4, 'played-actor', [], $principal, $attributes);
    $processor->addStorylineDetails(4, 'played-actor', [], $principal, $attributes);
    unset($transaction);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $character = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $expected = [
      'inherited' => 'Original', 'unchanged' => FALSE, 'fact' => 'Current',
      'tags' => ['current'], 'unknown' => NULL, '0' => 'numeric key',
    ];
    $character_expected = $expected;
    $character_expected['fact'] = 'Campaign';
    $character_expected['tags'] = ['old'];
    $this->assertSame($character_expected, $character['additional_attributes']);
    $this->assertSame($expected, $state['additional_attributes']);
    $this->assertSame(0, $state['hp']);
    $this->assertSame('Old', $character['age']);
    $this->assertSame(3, (int) $row['version']);
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());

    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };
    $runtime = $service->getState('40', 4);
    $this->assertSame($expected, $runtime['additional_attributes']);
    $runtime['additional_attributes']['fact'] = 'Stale replacement';
    unset($runtime['additional_attributes']['tags']);
    $saved = $service->setState('40', $runtime, NULL, 4);
    $this->assertSame($expected, $saved['additional_attributes']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertInstanceOf(\stdClass::class, json_decode($row['state_data'], FALSE, 512, JSON_THROW_ON_ERROR)->additional_attributes);

    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"additional_attributes":{"character_only":"C","shared":["old"]}}',
      'state_data' => '{"additional_attributes":{"state_only":"S","shared":["new"]}}',
    ])->condition('id', 40)->execute();
    $service->setState('40', $runtime, NULL, 4);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame(
      ['character_only' => 'C', 'shared' => ['new'], 'state_only' => 'S'],
      json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['additional_attributes']
    );
    $db->update('dc_campaign_characters')->fields(['state_data' => '{"additional_attributes":{}}'])
      ->condition('id', 40)->execute();
    $this->assertSame('C', $service->getState('40', 4)['additional_attributes']['character_only']);

    foreach ([
      ['state_data' => '{"additional_attributes":null}', 'character_data' => '{}'],
      ['state_data' => '{"additional_attributes":[]}', 'character_data' => '{}'],
      ['state_data' => '{"additional_attributes":{}}', 'character_data' => '{"additional_attributes":null}'],
      ['state_data' => '{"additional_attributes":{"fact":{"nested":true}}}', 'character_data' => '{}'],
      ['state_data' => '{}', 'character_data' => '{"additional_attributes":{"tags":[]}}'],
    ] as $invalid) {
      $db->update('dc_campaign_characters')->fields($invalid)->condition('id', 40)->execute();
      try {
        $service->setState('40', $runtime, NULL, 4);
        $this->fail('Invalid stored storyline attributes must not be overwritten.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_attributes_storage_invalid', $exception->getMessage());
      }
      try {
        $processor->addStorylineDetails(4, 'played-actor', [], $principal);
        $this->fail('Invalid stored storyline attributes must not be accepted as a no-op.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_attributes_storage_invalid', $exception->getMessage());
      }
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
      $this->assertSame($invalid['state_data'], $row['state_data']);
      $this->assertSame($invalid['character_data'], $row['character_data']);
    }
  }

  public function testStorylineAttributesRejectNestedObjectsWithoutWriting(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc',
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    try {
      $processor->addStorylineDetails(4, 'played-actor', [], $principal, ['nested' => ['a' => 'value']]);
      $this->fail('Nested attributes must not be written.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_actor_attributes_invalid', $exception->getMessage());
    }
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
  }

  public function testAmbiguousSourceActorsAreNotReused(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'pc', 'status' => 1,
    ])->execute();
    foreach ([40, 41] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'actor-' . $id, 'campaign_id' => 4,
        'source_character_id' => 17, 'instance_id' => 'pc-' . $id,
        'name' => 'Guide', 'type' => 'pc', 'status' => 1,
        'state_data' => '{"source_canonical_actor_id":"guide"}',
      ])->execute();
    }
    $this->expectExceptionMessage('storyline_actor_source_instance_ambiguous:guide');
    (new StorylineRealizationService($db))->findCampaignActorBySource(4, 'guide');
  }

  public function testPlacedActorIsResolvedUsingItsPublishedProvenance(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $service = new StorylineRealizationService($db);
    $actor = $service->findCampaignActorBySource(4, 'guide');
    $this->assertSame(40, (int) $actor['id']);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testCampaignActorIsReusedAfterCanonicalActorIsRemoved(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $db->delete('dc_campaign_characters')->condition('id', 17)->execute();
    $db->update('dc_campaign_characters')->fields(['source_character_id' => NULL])
      ->condition('id', 40)->execute();
    $service = new StorylineRealizationService($db);
    $this->assertSame(40, (int) $service->findCampaignActorBySource(4, 'guide')['id']);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testLockedIdentityLookupUsesCurrentReadsForEverySource(): void {
    $locks = [];
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('inTransaction')->willReturn(TRUE);
    $database->method('select')->willReturnCallback(static function (string $table) use (&$locks) {
      return new class($table, $locks) {
        private array $locks;
        private array $conditions = [];

        public function __construct(private string $table, array &$locks) {
          $this->locks = &$locks;
        }
        public function fields(string $alias, array $fields = []): static { return $this; }
        public function condition(string $field, mixed $value, ?string $operator = NULL): static {
          $this->conditions[$field] = $value;
          return $this;
        }
        public function range(int $start, int $length): static { return $this; }
        public function forUpdate(): static { $this->locks[] = $this->table; return $this; }
        public function execute(): static { return $this; }
        public function fetchAll(int $mode): array {
          if (($this->conditions['campaign_id'] ?? NULL) === 0) {
            return [['id' => 17, 'instance_id' => 'guide', 'type' => 'npc', 'status' => 1]];
          }
          return [[
            'id' => 40, 'instance_id' => 'placed-' . hash('sha256', "district\0placement"),
            'state_data' => json_encode([
              'content_id' => 'guide',
              'source_canonical_actor_id' => 'guide',
              '_spawn' => ['room_id' => 'district', 'placement_instance_id' => 'placement',
                'definition_version' => '1.0.0', 'definition_hash' => str_repeat('a', 64)],
            ], JSON_THROW_ON_ERROR),
          ]];
        }
      };
    });
    $actor = (new CampaignActorIdentityResolver($database))->findBySource(4, 'guide', TRUE);
    $this->assertSame(40, $actor['id']);
    $this->assertSame(['dc_campaign_characters'], $locks);
  }

  public function testExplicitClonesDoNotHideThePlacedActor(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    foreach ([41, 42] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'clone-' . $id, 'campaign_id' => 4,
        'source_character_id' => 17, 'instance_id' => 'clone-' . $id,
        'name' => 'Guide', 'type' => 'npc', 'status' => 1,
        'state_data' => '{"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
      ])->execute();
    }
    $service = new StorylineRealizationService($db);
    $this->assertSame(40, (int) $service->findCampaignActorBySource(4, 'guide')['id']);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $this->assertSame(3, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testExplicitCloneAtDefaultInstanceRequiresMapping(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 41, 'uuid' => 'clone-actor', 'campaign_id' => 4,
      'source_character_id' => 17, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'state_data' => '{"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_explicit_mapping_required:guide');
    (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  public function testDefaultStorylineInstanceDoesNotHidePlacedDuplicate(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 41, 'uuid' => 'storyline-actor', 'campaign_id' => 4,
      'source_character_id' => 17, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'state_data' => '{"content_id":"guide","source_canonical_actor_id":"guide"}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_source_instance_ambiguous:guide');
    (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  public function testStorylineReusesPlacementRegardlessOfPublishedVersion(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $storyline = $this->storyline('guide', 'Guide');
    $storyline['storyline_data']['metadata'] = [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [['actor_id' => 'guide', 'version' => '2.0.0']],
    ];
    $this->assertSame(['guide'], (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $storyline));
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testMultiplePlacementsRequireExplicitActorMapping(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $hash = str_repeat('a', 64);
    $contents = ['npcs' => [
      ['instance_id' => 'guide-placement', 'content_id' => 'guide', 'version' => '1.0.0', 'definition_snapshot' => ['payload_hash' => $hash]],
      ['instance_id' => 'another-placement', 'content_id' => 'guide', 'version' => '1.0.0', 'definition_snapshot' => ['payload_hash' => $hash]],
    ]];
    $db->update('dc_campaign_districts')->fields(['contents_data' => json_encode($contents, JSON_THROW_ON_ERROR)])->execute();
    $instance = 'placed-' . hash('sha256', "district\0another-placement");
    $db->insert('dc_campaign_characters')->fields([
      'id' => 41, 'uuid' => 'another-placed-actor', 'campaign_id' => 4,
      'source_character_id' => 17,
      'instance_id' => $instance, 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'state_data' => json_encode([
        'content_id' => 'guide',
        'source_canonical_actor_id' => 'guide',
        '_spawn' => [
          'room_id' => 'district', 'placement_instance_id' => 'another-placement',
          'definition_version' => '1.0.0', 'definition_hash' => $hash,
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $service = new StorylineRealizationService($db);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'), [
      'guide' => ['action' => 'map', 'runtime_instance_id' => $instance],
    ]));
    $this->expectExceptionMessage('storyline_actor_source_instance_ambiguous:guide');
    $service->findCampaignActorBySource(4, 'guide');
  }

  public function testPlacedActorIdentityDoesNotDependOnRoomContents(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $db->update('dc_campaign_districts')->fields(['contents_data' => '{"npcs":[]}'])->execute();
    $actor = (new StorylineRealizationService($db))->findCampaignActorBySource(4, 'guide');
    $this->assertSame(40, (int) $actor['id']);
  }

  public function testPlacedActorWithDifferentSourceIsNotMatched(): void {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    $db->update('dc_campaign_characters')->fields(['state_data' => '{"content_id":"other","source_canonical_actor_id":"other"}'])
      ->condition('id', 40)->execute();
    $this->assertNull((new StorylineRealizationService($db))->findCampaignActorBySource(4, 'guide'));
  }

  public function testPlacementBindsExistingStorylineActorThroughAuthority(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture();
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame(41, $receipt['actor_row_id']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 41)->execute()->fetchAssoc();
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('npc_guide', $row['instance_id']);
    $this->assertSame('district', $row['location_ref']);
    $this->assertSame(3, (int) $row['position_q']);
    $this->assertSame('8e754e64b8ae8df', $row['position_h3']);
    $this->assertSame('guide-placement', $state['_spawn']['placement_instance_id']);
    $this->assertSame('preserved', $state['campaign_fact']);
    $this->assertSame(3, (int) $row['version']);
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(['guide'], (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide')));
    $transaction->rollBack();
  }

  public function testRepeatedPlacementReusesActorWithoutMovingIt(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture();
    $transaction = $db->startTransaction();
    $first = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $db->delete('dc_campaign_characters')->condition('id', 17)->execute();
    $fields['instance_id'] = 'npc_guide';
    $repeated = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame($first['actor_row_id'], $repeated['actor_row_id']);
    $state = json_decode($fields['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $state['_spawn']['room_id'] = 'another-district';
    $state['_spawn']['placement_instance_id'] = 'another-placement';
    $fields['instance_id'] = 'placed-another';
    $fields['state_data'] = json_encode($state, JSON_THROW_ON_ERROR);
    $fields['last_room_id'] = $fields['location_ref'] = 'another-district';
    $fields['position_q'] = 7;
    $fields['position_h3'] = '8e754e64b8ae8df';
    $second = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame($first['actor_row_id'], $second['actor_row_id']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $first['actor_row_id'])->execute()->fetchAssoc();
    $this->assertSame('district', $row['location_ref']);
    $this->assertSame(3, (int) $row['position_q']);
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  #[DataProvider('placementOrderProvider')]
  public function testProjectionAndStorylineShareOneActorInEitherOrder(bool $storyline_first): void {
    $db = $this->database();
    foreach (['dc_campaign_districts', 'dc_campaign_district_states'] as $table) {
      $db->schema()->createTable($table, dungeoncrawler_content_schema()[$table]);
    }
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"name":"Guide","canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $authority = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(AccountProxyInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('current_user', $principal);
    $container->set('dungeoncrawler_content.actor_command_processor', $authority);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    $source = ['placement_id' => 'district', 'source_room_id' => 'room', 'room_version_id' => 'version'];
    $room = [
      'room_id' => 'district',
      '_layout_data' => [
        'hexes' => [['q' => 3, 'r' => 2, 'h3_index_res14' => '8e754e64b8ae8df']],
        'metadata' => ['campaign_source' => $source],
      ],
      '_contents_data' => [
        '_source' => $source,
        'npcs' => [[
          'instance_id' => 'guide-placement', 'content_id' => 'guide', 'version' => '1.0.0',
          'position' => ['q' => 3, 'r' => 2], 'definition_snapshot' => [
            'payload_hash' => str_repeat('a', 64),
            'payload' => ['actor_type' => 'npc', 'display_name' => 'Guide',
              'state_data' => ['level' => 1, 'hp_current' => 10, 'max_hp' => 10, 'ac' => 10]],
          ],
        ]],
      ],
    ];
    $storyline = $this->storyline('guide', 'Guide');
    $realization = new StorylineRealizationService($db, NULL, NULL, $authority, $principal);
    $projection = new CanonicalRoomProjectionService($db);
    $transaction = $db->startTransaction();
    try {
      if ($storyline_first) {
        $realization->realizeStorylineNpcs(4, $storyline);
      }
      $projection->persistProjectedRoom(4, $room, 100);
      $realization->realizeStorylineNpcs(4, $storyline);
      $projection->persistProjectedRoom(4, $room, 101);
      $realization->realizeStorylineNpcs(4, $storyline);
      $actors = $db->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('campaign_id', 4)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $this->assertCount(1, $actors);
      $this->assertSame(17, (int) $actors[0]['source_character_id']);
      if ($storyline_first) {
        $this->assertSame('npc_guide', $actors[0]['instance_id']);
      }
      else {
        $this->assertStringStartsWith('placed-', $actors[0]['instance_id']);
      }
      $this->assertSame('district', $actors[0]['location_ref']);
      $this->assertSame(3, (int) $actors[0]['position_q']);
      $this->assertSame('guide-placement', json_decode($actors[0]['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['_spawn']['placement_instance_id']);
      $this->assertArrayNotHasKey('source_canonical_actor_version', json_decode($actors[0]['state_data'], TRUE, 512, JSON_THROW_ON_ERROR));
      $transaction->rollBack();
      $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')
        ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $db->select('dc_campaign_districts', 'r')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public static function placementOrderProvider(): array {
    return ['storyline first' => [TRUE], 'placement first' => [FALSE]];
  }

  public function testPlacementBindsRegardlessOfSourceVersion(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture('2.0.0');
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame(41, $receipt['actor_row_id']);
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  public function testPlacementDoesNotDependOnSourcePin(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture();
    $db->schema()->createTable('dc_storyline_actor_source_bindings', dungeoncrawler_content_schema()['dc_storyline_actor_source_bindings']);
    $uuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $hash = str_repeat('b', 64);
    $state = [
      'content_id' => 'guide', 'source_canonical_actor_id' => 'guide',
      'source_canonical_actor_version' => '1.0.0', 'storyline_actor_source_hash' => $hash,
    ];
    $db->update('dc_campaign_characters')->fields([
      'uuid' => $uuid, 'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
    ])->condition('id', 41)->execute();
    $transaction = $db->startTransaction();
    (new \Drupal\dungeoncrawler_content\Service\StorylineActorSourceBindingStorage($db))
      ->record(41, 4, 'npc_guide', 'guide', 17, $hash);
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame(41, $receipt['actor_row_id']);
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  public function testExplicitStorylineCloneRemainsSeparateFromPlacement(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture();
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"guide","source_canonical_actor_version":"1.0.0","_campaign_identity":{"explicit_clone":true}}',
    ])->condition('id', 41)->execute();
    $fields += [
      'name' => 'Guide', 'role' => 'npc', 'lifecycle_state' => 'campaign_npc',
      'character_data' => '{"name":"Guide"}', 'status' => 1,
    ];
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertNotSame(41, $receipt['actor_row_id']);
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  public function testUnplacedStorylineActorDoesNotRequireRoomContentsToBind(): void {
    [$db, $processor, $principal, $fields] = $this->unplacedGuideFixture();
    $contents = json_decode((string) $db->select('dc_campaign_districts', 'r')->fields('r', ['contents_data'])
      ->condition('room_id', 'district')->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $contents['npcs'][] = $contents['npcs'][0];
    $contents['npcs'][1]['instance_id'] = 'another-placement';
    $db->update('dc_campaign_districts')->fields(['contents_data' => json_encode($contents, JSON_THROW_ON_ERROR)])
      ->condition('room_id', 'district')->execute();
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal, TRUE);
    $this->assertSame(41, $receipt['actor_row_id']);
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  private function unplacedGuideFixture(string $version = '1.0.0'): array {
    $db = $this->database();
    $this->insertPlacedGuide($db);
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $placed = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $db->delete('dc_campaign_characters')->condition('id', 40)->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 41, 'uuid' => 'storyline-actor', 'campaign_id' => 4, 'source_character_id' => 17,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'campaign_npc', 'version' => 3, 'hp_current' => 5, 'hp_max' => 10,
      'location_type' => 'room', 'location_ref' => 'district',
      'character_data' => '{"name":"Guide"}',
      'state_data' => json_encode([
        'content_id' => 'guide', 'source_canonical_actor_id' => 'guide',
        'source_canonical_actor_version' => $version, 'campaign_fact' => 'preserved',
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $fields = [
      'campaign_id' => 4, 'instance_id' => $placed['instance_id'], 'type' => 'npc',
      'state_data' => $placed['state_data'], 'position_q' => 3, 'position_r' => 2,
      'position_h3' => '8e754e64b8ae8df', 'location_type' => 'room',
      'location_ref' => 'district', 'last_room_id' => 'district',
    ];
    return [$db, $this->storylineDetailsProcessor($db, $authorization), $principal, $fields];
  }

  private function insertPlacedGuide(Connection $db): void {
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, contents_data TEXT)');
    $hash = str_repeat('a', 64);
    $placement = [
      'instance_id' => 'guide-placement', 'content_id' => 'guide', 'version' => '1.0.0',
      'definition_snapshot' => ['payload_hash' => $hash],
    ];
    $db->insert('dc_campaign_districts')->fields([
      'campaign_id' => 4, 'room_id' => 'district',
      'contents_data' => json_encode(['npcs' => [$placement]], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'placed-actor', 'campaign_id' => 4,
      'source_character_id' => 17,
      'instance_id' => 'placed-' . hash('sha256', "district\0guide-placement"),
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'state_data' => json_encode([
        'content_id' => 'guide',
        'source_canonical_actor_id' => 'guide',
        '_spawn' => [
          'room_id' => 'district', 'placement_instance_id' => 'guide-placement',
          'definition_version' => '1.0.0', 'definition_hash' => $hash,
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
  }

  public function testSourceIdentityDoesNotOverrideConflictingContentIdentity(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'pc', 'status' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'source_character_id' => 17,
      'instance_id' => 'pc-4-17', 'name' => 'Guide', 'type' => 'pc', 'status' => 1,
      'state_data' => '{"content_id":"different","source_canonical_actor_id":"guide"}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_source_conflict:guide');
    (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  public function testStorylineActorDetailsRequireCampaignAuthorization(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'version' => 3, 'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(FALSE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    try {
      $processor->addStorylineDetails(4, 'played-actor', [], $principal, ['secret' => 'Deep water']);
      $this->fail('A non-member cannot add actor details.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query("SELECT character_data FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
    $this->assertSame(3, (int) $db->query("SELECT version FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
  }

  public function testStorylineCampaignDetailsDoNotRunAuthoringValidation(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'version' => 3, 'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization, FALSE);
    $processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Deep water'], $principal);
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('uuid', 'played-actor')->execute()->fetchAssoc();
    $this->assertSame('Deep water', json_decode($after['character_data'], TRUE)['fears']);
    $this->assertSame(3, (int) $after['version']);
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
  }

  public function testStorylineDoesNotModifyArchivedActors(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'archived-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 2, 'version' => 3,
      'character_data' => '{"fears":"Existing"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $this->assertSame([], $processor->addStorylineDetails(4, 'archived-actor', ['fears' => 'Incoming'], $principal)['changed']);
    try {
      $processor->addStorylineDetails(4, 'archived-actor', ['bonds' => 'Incoming'], $principal);
      $this->fail('Archived actor details must not be modified.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_archived:40', $exception->getMessage());
    }
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame('{"fears":"Existing"}', $row['character_data']);
    $this->assertSame(3, (int) $row['version']);
  }

  public function testActorAdditionRollsBackWithStorylineAttachment(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'version' => 3,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $transaction = $db->startTransaction();
    $this->assertTrue($processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Deep water'], $principal, ['secret' => 'A clue'])['committed']);
    $transaction->rollBack();
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_command_receipts}')->fetchField());
  }

  public function testStorylineDetailsPreserveCampaignRuntimeDefaults(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'default_character_data' => '{"fears":"Inherited"}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'source_character_id' => 17,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc', 'version' => 3,
      'character_data' => '{}', 'default_character_data' => '{"fears":"Inherited"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $result = $processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Incoming'], $principal);
    $this->assertSame([], $result['changed']);
    $this->assertSame('{}', $db->query("SELECT character_data FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
  }

  private function storylineDetailsProcessor(Connection $db, CampaignAuthorizationService $authorization, bool $valid = TRUE): ActorCommandProcessor {
    $catalog = $this->createMock(ActorCatalogService::class);
    $validation = $this->createMock(\Drupal\dungeoncrawler_content\Service\StateValidationService::class);
    if ($valid) {
      $validator = new ActorDocumentValidator(new DefinitionSchemaValidator(), $catalog);
      $validation->method('validateActor')->willReturnCallback($validator->validate(...));
    }
    else {
      $validation->method('validateActor')->willReturn([
        'valid_for_save' => FALSE, 'profile' => 'actor_authoring', 'rules_version' => '1',
        'ready_for_publication' => FALSE, 'checks' => [], 'next_steps' => [],
        'findings' => [['blocking' => TRUE, 'path' => '/narrative/fears', 'message' => 'Invalid']],
      ]);
    }
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $next_uuid = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$next_uuid): string {
      return sprintf('00000000-0000-4000-8000-%012d', ++$next_uuid);
    });
    return new ActorCommandProcessor(
      $db, new DefinitionSchemaValidator(),
      new ActorDocumentConverter($catalog),
      $validation, $time, $uuid, $authorization
    );
  }

  public function testActorAuthorityRecordsVersionsWithItsWrite(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 1, 'campaign_id' => 0,
      'instance_id' => 'guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'name' => 'Guide', 'version' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","history":"First"}',
    ])->execute();
    $converter = $this->createMock(ActorDocumentConverter::class);
    $converter->method('convertRow')->willReturnCallback(static fn(array $row): array => [
      'issues' => [], 'document' => ['name' => $row['name']],
    ]);
    $validation = $this->createMock(\Drupal\dungeoncrawler_content\Service\StateValidationService::class);
    $validation->method('validateActor')->willReturn([
      'valid_for_save' => TRUE, 'profile' => 'actor_authoring', 'rules_version' => '1',
      'ready_for_publication' => TRUE, 'checks' => [], 'next_steps' => [],
    ]);
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('command-1');
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn('1');
    $processor = new ActorCommandProcessor($db, new DefinitionSchemaValidator(), $converter, $validation, $time, $uuid);
    $storage = new CanonicalActorVersionStorage($db);
    try {
      $processor->commitPrepared('library-actor', 1, 'actor.template.import', [
        'name' => 'Changed without a new version',
        'character_data' => '{"canonical_actor_version":"1.0.0","history":"Changed"}',
      ], $principal);
      $this->fail('A first edit must not change an existing canonical version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.0', $exception->getMessage());
    }
    $this->assertSame('Guide', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', 17)->execute()->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
    $processor->commitPrepared('library-actor', 1, 'actor.template.import', [
      'name' => 'Changed guide',
      'character_data' => '{"canonical_actor_version":"1.0.1","history":"Second"}',
    ], $principal);
    $this->assertSame('Guide', $storage->load('guide', '1.0.0')['name']);
    $this->assertSame('Changed guide', $storage->load('guide', '1.0.1')['name']);
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['version'])->condition('id', 17)->execute()->fetchField());

    try {
      $processor->commitPrepared('library-actor', 2, 'actor.template.import', [
        'name' => 'Changed again',
        'character_data' => '{"canonical_actor_version":"1.0.1","history":"Wrong"}',
      ], $principal);
      $this->fail('A changed actor must have a new canonical version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.1', $exception->getMessage());
    }
    $this->assertSame('Changed guide', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', 17)->execute()->fetchField());
  }

  public function testTemplateImportAcceptsCanonicalExperiencePoints(): void {
    $this->assertContains(
      'experience_points',
      ActorCommandProcessor::PREPARED_CREATES['actor.template.import']
    );
  }

  public function testCanonicalActorVersionsKeepPortableSources(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    $storage = new CanonicalActorVersionStorage($db);
    $row = [
      'id' => 17, 'uuid' => 'host-specific', 'uid' => 42, 'campaign_id' => 0,
      'instance_id' => 'guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'name' => 'Guide', 'character_data' => '{"canonical_actor_version":"1.0.0","history":"First"}',
      'state_data' => '{"stats":{"currentHp":10}}',
    ];
    $transaction = $db->startTransaction();
    $this->assertSame(['actor_id' => 'guide', 'version' => '1.0.0'], $storage->record($row));
    $this->assertSame(['actor_id' => 'guide', 'version' => '1.0.0'], $storage->record($row));
    $first = $storage->load('guide', '1.0.0');
    $this->assertArrayNotHasKey('id', $first);
    $this->assertArrayNotHasKey('uuid', $first);
    $this->assertArrayNotHasKey('uid', $first);
    $row['character_data'] = '{"canonical_actor_version":"1.0.0","history":"Changed"}';
    try {
      $storage->capture($row);
      $this->fail('Capture cannot select a stale version for a changed source.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.0', $exception->getMessage());
    }
    $row['character_data'] = '{"canonical_actor_version":"1.0.1","history":"Changed"}';
    $storage->record($row);
    unset($transaction);
    $this->assertSame('First', json_decode($storage->load('guide', '1.0.0')['character_data'], TRUE)['history']);
    $this->assertSame('Changed', json_decode($storage->load('guide', '1.0.1')['character_data'], TRUE)['history']);

    $transaction = $db->startTransaction();
    $row['character_data'] = '{"canonical_actor_version":"1.0.2","history":"Rolled back"}';
    $storage->record($row);
    $transaction->rollBack();
    unset($transaction);
    $this->expectExceptionMessage('canonical_actor_version_not_found:guide:1.0.2');
    $storage->load('guide', '1.0.2');
  }

  public function testActorCapturesIncludeDirectReferencesAndDeduplicateCast(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (['guide' => 'npc', 'hero' => 'pc', 'ally' => 'pc'] as $id => $type) {
      $db->insert('dc_campaign_characters')->fields([
        'uuid' => $id . '-uuid', 'campaign_id' => 0, 'instance_id' => $id,
        'type' => $type, 'name' => $id, 'status' => 1, 'lifecycle_state' => 'canonical_template',
        'character_data' => '{"canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
      ])->execute();
    }
    $definition = [
      'metadata' => ['storyline_builder' => []],
      'contacts' => [
        ['entity_type' => 'campaign_npc', 'entity_id' => 'guide'],
        ['entity_type' => 'character_template', 'entity_id' => 'ally'],
      ],
      'asset_references' => [
        ['asset_type' => 'actor', 'asset_id' => 'guide'],
        ['asset_type' => 'character', 'asset_id' => 'hero'],
        ['asset_type' => 'room', 'asset_id' => 'unassigned-room'],
      ],
    ];
    $service = new StorylineRealizationService($db);
    $expected = [
      ['actor_id' => 'guide', 'version' => '1.0.0'],
      ['actor_id' => 'hero', 'version' => '1.0.0'],
      ['actor_id' => 'ally', 'version' => '1.0.0'],
    ];
    $this->assertSame($expected, $service->describeStorylineActorVersions($definition));
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
    $transaction = $db->startTransaction();
    $this->assertSame($expected, $service->captureStorylineActorVersions($definition));
    unset($transaction);
    $this->assertSame('pc', (new CanonicalActorVersionStorage($db))->load('hero', '1.0.0')['type']);
  }

  public function testStorylineCopiesLatestActorThenReusesCampaignInstance(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'First guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template', 'status' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","backstory":"First"}', 'state_data' => '{}',
    ])->execute();
    $storage = new CanonicalActorVersionStorage($db);
    $transaction = $db->startTransaction();
    $storage->record($db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    $db->update('dc_campaign_characters')->fields([
      'name' => 'Second guide',
      'character_data' => '{"canonical_actor_version":"1.0.1","backstory":"Second"}',
    ])->condition('id', 17)->execute();
    $storage->record($db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    unset($transaction);
    $storyline = $this->storyline('guide', 'Story');
    $storyline['storyline_data']['metadata'] = [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
    ];
    $realization = $this->realizationWithActorAuthority($db);
    $realization->realizeStorylineNpcs(4, $storyline);
    $first = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $this->assertSame('Second guide', $first['name']);
    $this->assertSame('Second', json_decode($first['character_data'], TRUE)['backstory']);
    $realization->realizeStorylineNpcs(4, $storyline);
    $this->assertSame($first, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());

    $db->update('dc_campaign_characters')->fields(['name' => 'Campaign guide', 'version' => 3])
      ->condition('id', $first['id'])->execute();
    $first = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $storyline['storyline_data']['metadata']['actor_source_captures'][0]['version'] = '1.0.1';
    $realization->realizeStorylineNpcs(4, $storyline);
    $this->assertSame($first, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());
    $db->delete('dc_campaign_characters')->condition('id', 17)->execute();
    $realization->realizeStorylineNpcs(4, $storyline);
    $this->assertSame($first, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());
  }

  public function testVersionedCampaignActorDoesNotBackfillChangedCanonicalDefaults(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'default_character_data' => '{"backstory":"Later canonical history"}',
    ])->execute();
    foreach ([
      40 => ['{"name":"Guide","source_canonical_actor_id":"guide","source_canonical_actor_version":"1.0.0"}', '{}'],
      41 => ['{"name":"Guide"}', '{"source_canonical_actor_id":"guide","source_canonical_actor_version":"1.0.0"}'],
      42 => ['{"name":"Guide"}', '{}'],
    ] as $id => [$character_data, $state_data]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'campaign-' . $id, 'campaign_id' => 4,
        'source_character_id' => 17, 'instance_id' => 'npc_' . $id,
        'name' => 'Guide', 'type' => 'npc', 'hp_current' => 10, 'hp_max' => 10,
        'character_data' => $character_data, 'state_data' => $state_data,
      ])->execute();
    }
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $this->assertNull($service->getState('40', 4)['basicInfo']['backstory']);
    $this->assertNull($service->getState('41', 4)['basicInfo']['backstory']);
    $this->assertNull($service->getState('42', 4)['basicInfo']['backstory']);
    $service->updateHitPoints('41', -1, FALSE, 4, 'npc_41');
    $this->assertNull($service->getState('41', 4)['basicInfo']['backstory']);
    $state = json_decode((string) $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['state_data'])->condition('id', 41)->execute()->fetchField(), TRUE);
    $this->assertSame('guide', $state['source_canonical_actor_id']);
    $this->assertSame('1.0.0', $state['source_canonical_actor_version']);
  }

  public function testInventoryCollectionsReplaceDefaultsInsteadOfMergingItems(): void {
    $db = $this->database();
    $default_inventory = [
      'carried' => [['id' => 'old-one'], ['id' => 'old-two']],
      'worn' => ['weapons' => [['id' => 'old-weapon']], 'armor' => ['id' => 'old-armor', 'bulk' => 3]],
      'currency' => ['gp' => 5],
    ];
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'campaign-40', 'campaign_id' => 4,
      'instance_id' => 'npc_40', 'name' => 'Guide', 'type' => 'npc',
      'hp_current' => 10, 'hp_max' => 10,
      'default_character_data' => json_encode(['inventory' => $default_inventory]),
      'character_data' => json_encode(['inventory' => [
        'carried' => [['id' => 'new-one']],
        'worn' => ['weapons' => [], 'armor' => ['id' => 'new-armor']],
      ]]),
      'state_data' => '{}',
    ])->execute();
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([['id' => 'new-one']], $inventory['carried']);
    $this->assertSame([], $inventory['worn']['weapons']);
    $this->assertSame(['id' => 'new-armor'], $inventory['worn']['armor']);
    $this->assertSame(5, $inventory['currency']['gp']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode(['inventory' => [
        'carried' => [], 'worn' => ['armor' => NULL, 'weapons' => []],
      ]]),
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([], $inventory['carried']);
    $this->assertSame([], $inventory['worn']['weapons']);
    $this->assertNull($inventory['worn']['armor']);
    $this->assertSame(5, $inventory['currency']['gp']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"inventory":[]}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertArrayNotHasKey('carried', $inventory);
    $this->assertNull($inventory['worn']['armor']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"inventory":[{"id":"only-item"}]}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame(['id' => 'only-item'], $inventory[0]);
    $this->assertArrayNotHasKey('carried', $inventory);

    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"inventory":[{"id":"legacy"}]}',
      'state_data' => '{"inventory":{"carried":[]}}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([], $inventory['carried']);
    $this->assertArrayNotHasKey(0, $inventory);
  }

  public function testGameplayCannotWriteCanonicalActorWithoutCampaignInstance(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Canonical guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'hp_current' => 10, 'hp_max' => 10,
      'character_data' => '{"name":"Canonical guide","canonical_actor_version":"1.0.0"}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc();
    $effects = $this->createMock(ActiveEffectStoreService::class);
    $effects->expects($this->never())->method('syncCharacterImpacts');
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $effects,
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };
    try {
      $service->updateHitPoints('17', -1);
      $this->fail('Gameplay must not overwrite the canonical actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_state_write_forbidden:17', $exception->getMessage());
    }
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
  }

  public function testCampaignWritesUsingSourceIdDoNotChangeCanonicalActorOrOtherCampaign(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Canonical guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"name":"Canonical guide","canonical_actor_version":"1.0.0"}',
    ])->execute();
    foreach ([4, 5] as $campaign_id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $campaign_id * 10, 'uuid' => 'campaign-' . $campaign_id,
        'campaign_id' => $campaign_id, 'source_character_id' => 17, 'instance_id' => 'npc_guide',
        'name' => 'Campaign ' . $campaign_id, 'type' => 'npc', 'hp_current' => 10, 'hp_max' => 10,
        'character_data' => json_encode(['name' => 'Campaign ' . $campaign_id]),
        'state_data' => '{"resources":{"hitPoints":{"current":10,"max":10,"temporary":0}}}',
        'updated' => $campaign_id,
      ])->execute();
    }
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', [17, 50], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $effects = $this->createMock(ActiveEffectStoreService::class);
    $effects->expects($this->exactly(3))->method('syncCharacterImpacts')->with('40', [], 4, 'npc_guide');
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $effects,
    ) extends CharacterStateService {
      public function saveWithoutExplicitRow(string $reference, array $state): void {
        $this->saveState($reference, $state);
      }

      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $state = $service->getState('17', 4, 'npc_guide');
    $this->assertSame('40', $state['characterId']);
    $this->assertSame('Campaign 4', $state['basicInfo']['name']);
    $this->assertSame(7, $service->updateHitPoints('17', -3, FALSE, 4, 'npc_guide')['current']);
    $state = $service->getState('17', 4, 'npc_guide');
    $state['basicInfo']['name'] = 'Played guide';
    $result = $service->setState('17', $state, NULL, 4, 'npc_guide');
    $this->assertSame('40', $result['characterId']);
    $this->assertSame('Played guide', $result['basicInfo']['name']);
    $this->assertSame(7, $result['resources']['hitPoints']['current']);
    $result['basicInfo']['name'] = 'Still campaign-local';
    $service->saveWithoutExplicitRow('17', $result);
    $this->assertSame('Still campaign-local', $service->getState('40', 4)['basicInfo']['name']);
    try {
      $service->setState('17', $state, NULL, 6);
      $this->fail('A missing campaign actor must not write the canonical source.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Campaign actor not found: 17', $exception->getMessage());
    }
    try {
      $service->updateHitPoints('17', -1, FALSE, 6);
      $this->fail('A missing campaign actor must not write through an action.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Campaign actor not found: 17', $exception->getMessage());
    }
    foreach ([
      static fn() => $service->getState('50', 4),
      static fn() => $service->setState('50', $state, NULL, 4),
      static fn() => $service->updateHitPoints('50', -1, FALSE, 4),
      static fn() => $service->getState('40', 4, 'different-instance'),
      static fn() => $service->setState('40', $state, NULL, 4, 'different-instance'),
    ] as $wrong_scope) {
      try {
        $wrong_scope();
        $this->fail('A campaign actor must not be accessed in another scope.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringStartsWith('Campaign actor not found:', $exception->getMessage());
      }
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', [17, 50], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame($before, $after);
  }

  #[DataProvider('actorTypes')]
  public function testNewCampaignActorStartsFromCanonicalSheetWithoutRegeneration(string $type): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 9, 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => $type, 'role' => 'broker', 'lifecycle_state' => 'canonical_template',
      'status' => 1, 'level' => 8, 'hp_current' => 31, 'hp_max' => 31,
      'armor_class' => 22, 'state_data' => '{"description":"Original history","stats":{"currentHp":31}}',
      'character_data' => '{"name":"Guide","backstory":"Original history","canonical_actor_version":"1.0.0"}',
    ])->execute();
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->never())->method('enqueueNpcSheetGeneration');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Different storyline'));

    $instance = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
    $this->assertSame($type, $instance['type']);
    $this->assertSame($type === 'pc' ? 'campaign_runtime' : 'campaign_npc', $instance['lifecycle_state']);
    $this->assertSame(9, (int) $instance['uid']);
    $this->assertSame(17, (int) $instance['character_id']);
    $this->assertSame(17, (int) $instance['source_character_id']);
    $this->assertSame(31, (int) $instance['hp_current']);
    $this->assertSame(22, (int) $instance['armor_class']);
    $this->assertSame('Original history', json_decode($instance['state_data'], TRUE)['description']);
    $this->assertSame('guide', json_decode($instance['state_data'], TRUE)['source_canonical_actor_id']);
    $this->assertArrayNotHasKey('source_canonical_actor_version', json_decode($instance['state_data'], TRUE));
    $this->assertSame('Original history', json_decode($instance['character_data'], TRUE)['backstory']);
    $this->assertArrayNotHasKey('canonical_actor_version', json_decode($instance['character_data'], TRUE));
    $this->assertSame(8, (int) $instance['level']);
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testRealizedCampaignActorDoesNotRunAuthoringValidation(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'character_data' => '{"canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $service = new StorylineRealizationService($db, NULL, NULL, $this->storylineDetailsProcessor($db, $authorization, FALSE), $principal);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testNpcServiceCreatesThroughActorAuthority(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $membership = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $service = new \Drupal\dungeoncrawler_content\Service\NpcService(
      $db, $principal, $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
      NULL, $membership, $this->storylineDetailsProcessor($db, $authorization)
    );
    $npc = $service->createNpc(4, ['name' => 'Guide']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $npc['id'])->execute()->fetchAssoc();
    $this->assertSame('campaign_4_npc_guide', $row['instance_id']);
    $this->assertSame(9, (int) $row['uid']);
    $this->assertNotEmpty($row['uuid']);
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testGalleryAssignmentsCreateDistinctExplicitClonesThroughAuthority(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'lifecycle_state' => 'npc_gallery_template',
      'character_data' => '{"name":"Guide"}', 'state_data' => '{"npc_profile":{"is_gallery_entry":1}}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $membership = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $service = new \Drupal\dungeoncrawler_content\Service\NpcService(
      $db, $principal, $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
      NULL, $membership, $this->storylineDetailsProcessor($db, $authorization)
    );
    $first = $service->assignGalleryEntryToScene(17, 4, 'room-1');
    $second = $service->assignGalleryEntryToScene(17, 4, 'room-2');
    $this->assertSame('campaign_4_gallery_17', $first['entity_ref']);
    $this->assertSame('campaign_4_gallery_17_2', $second['entity_ref']);
    $rows = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(2, $rows);
    foreach ($rows as $row) {
      $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertTrue($state['_campaign_identity']['explicit_clone']);
      $this->assertSame(17, $state['npc_profile']['gallery_source_id']);
    }
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
  }

  public function testGalleryCreationUsesActorAuthorityAndAllocatesDistinctIdentities(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $service = new \Drupal\dungeoncrawler_content\Service\NpcService(
      $db, $principal, $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
      NULL, $this->createMock(CampaignMembershipService::class),
      $this->storylineDetailsProcessor($db, $authorization)
    );
    $first = $service->createGalleryEntry(['name' => 'Guide', 'npc_archetype' => 'guard']);
    $second = $service->createGalleryEntry(['name' => 'Guide', 'npc_archetype' => 'guard']);
    $this->assertNotSame($first['entity_ref'], $second['entity_ref']);
    $this->assertSame(1, $first['is_gallery_entry']);
    $this->assertSame('guard', $first['npc_archetype']);
    $rows = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 0)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(2, $rows);
    $this->assertNotSame($rows[0]['uuid'], $rows[1]['uuid']);
    $this->assertSame(9, (int) $rows[0]['uid']);
    $this->assertSame(2, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(2, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testGalleryCreationRollsBackWhenActorValidationFails(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $service = new \Drupal\dungeoncrawler_content\Service\NpcService(
      $db, $principal, $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
      NULL, $this->createMock(CampaignMembershipService::class),
      $this->storylineDetailsProcessor($db, $authorization, FALSE)
    );
    try {
      $service->createGalleryEntry(['name' => 'Guide', 'npc_archetype' => 'guard']);
      $this->fail('Invalid gallery actors must not be persisted.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith('actor_contract_invalid:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testNpcCreationRollsBackActorAuthorityWhenDependentWriteFails(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $membership = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $institutions = $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class);
    $institutions->method('syncCampaignNpcMemberships')->willThrowException(new \RuntimeException('membership write failed'));
    $service = new \Drupal\dungeoncrawler_content\Service\NpcService(
      $db, $principal, $this->createMock(NpcSheetGenerationService::class), $institutions,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
      NULL, $membership, $this->storylineDetailsProcessor($db, $authorization)
    );
    try {
      $service->createNpc(4, ['name' => 'Guide']);
      $this->fail('Dependent failure must roll back NPC creation.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('membership write failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  #[DataProvider('invalidManualActorIdentityProvider')]
  public function testManualActorAuthorityRejectsReservedOrForgedIdentity(string $instance, array $state, string $message): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $transaction = $db->startTransaction();
    try {
      $this->storylineDetailsProcessor($db, $authorization)->createPrepared('actor.campaign.create', [
        'campaign_id' => 4, 'instance_id' => $instance, 'type' => 'npc',
        'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
      ], $principal);
      $this->fail('A manual actor must not impersonate a canonical or placed actor.');
    }
    catch (\DomainException|\InvalidArgumentException $exception) {
      $this->assertSame($message, $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')
      ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $transaction->rollBack();
  }

  public static function invalidManualActorIdentityProvider(): array {
    return [
      'canonical id' => ['guide', [], 'actor_campaign_create_canonical_identity:guide'],
      'placed id' => ['placed-fake', [], 'actor_campaign_create_identity_invalid'],
      'canonical content' => ['custom', ['content_id' => 'guide'], 'actor_campaign_create_identity_invalid'],
      'placement provenance' => ['custom', ['_spawn' => []], 'actor_campaign_create_identity_invalid'],
      'canonical provenance' => ['custom', ['source_canonical_actor_id' => 'guide'], 'actor_campaign_create_identity_invalid'],
      'pinned provenance' => ['custom', ['storyline_actor_source_hash' => str_repeat('a', 64)], 'actor_campaign_create_identity_invalid'],
    ];
  }

  public function testCharacterStateResolutionDoesNotConfuseFollowersWithOwners(): void {
    $db = $this->database();
    foreach ([
      [17, 0, NULL, 'library-hero', 'pc', 1],
      [18, 4, 17, 'campaign-hero', 'pc', 2],
      [19, 4, 17, 'library-owner-follower', 'npc', 4],
      [20, 4, NULL, 'campaign-only-hero', 'pc', 1],
      [21, 4, 20, 'campaign-owner-follower', 'npc', 5],
      [22, 5, NULL, 'other-campaign-hero', 'pc', 1],
      [23, 0, NULL, 'unattached-hero', 'pc', 1],
      [25, 4, 23, 'unattached-owner-follower', 'npc', 6],
    ] as [$id, $campaign, $source, $instance, $type, $updated]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => $campaign, 'source_character_id' => $source,
        'instance_id' => $instance, 'name' => $instance, 'type' => $type,
        'character_data' => '{}', 'state_data' => '{}', 'updated' => $updated,
      ])->execute();
    }
    $db->schema()->createTable('dc_storyline_actor_source_bindings', dungeoncrawler_content_schema()['dc_storyline_actor_source_bindings']);
    $actor_uuid = '11111111-1111-4111-8111-111111111111';
    $db->update('dc_campaign_characters')->fields(['uuid' => $actor_uuid])->condition('id', 18)->execute();
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 18, 'actor_uuid' => $actor_uuid, 'campaign_id' => 4,
      'instance_id' => 'campaign-hero', 'actor_id' => 'library-hero',
      'source_character_id' => 17, 'source_hash' => str_repeat('a', 64),
    ])->execute();
    $effects = $this->createMock(FeatEffectManager::class);
    $effects->method('buildEffectState')->willReturn([
      'spell_augments' => [],
      'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
      'derived_adjustments' => ['flags' => [], 'computed_speed' => 25, 'hp_max_bonus' => 0, 'initiative_bonus' => 0, 'perception_bonus' => 0],
    ]);
    $service = new class(
      $db, $this->createMock(AccountProxyInterface::class), $effects,
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class)
    ) extends CharacterStateService {
      public ?array $savedRow = NULL;

      protected function saveState(string $character_id, array $state, ?array $campaign_row = NULL): void {
        $this->savedRow = $campaign_row;
      }
    };
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer(new ContainerBuilder());
    try {
      $this->assertSame('18', $service->getState('17', 4)['characterId']);
      $this->assertSame('20', $service->getState('20', 4)['characterId']);
      $this->assertSame('21', $service->getState('21', 4)['characterId']);
      $service->setState('17', [], campaign_id: 4);
      $this->assertSame(18, (int) $service->savedRow['id']);
      $service->setState('20', [], campaign_id: 4);
      $this->assertSame(20, (int) $service->savedRow['id']);
      foreach (['23', '22'] as $id) {
        foreach (['getState', 'setState'] as $operation) {
          try {
            $operation === 'getState' ? $service->getState($id, 4) : $service->setState($id, [], campaign_id: 4);
            $this->fail('A missing or cross-campaign actor must not resolve.');
          }
          catch (\InvalidArgumentException $exception) {
            $this->assertSame('Campaign actor not found: ' . $id, $exception->getMessage());
          }
        }
      }
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testFullCharacterStateSavePreservesPlacementIdentity(): void {
    $db = $this->database();
    $identity = [
      'content_id' => 'guide', 'source_canonical_actor_id' => 'guide',
      '_spawn' => ['room_id' => 'district', 'placement_instance_id' => 'guide-placement'],
      '_campaign_identity' => ['explicit_clone' => TRUE],
    ];
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'placed-actor', 'campaign_id' => 4, 'instance_id' => 'placed-guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'character_data' => '{}', 'state_data' => json_encode($identity, JSON_THROW_ON_ERROR),
    ])->execute();
    $effects = $this->createMock(FeatEffectManager::class);
    $effects->method('buildEffectState')->willReturn([
      'spell_augments' => [],
      'training_grants' => ['skills' => [], 'lore' => [], 'weapons' => [], 'armor' => []],
      'derived_adjustments' => ['flags' => [], 'computed_speed' => 25, 'hp_max_bonus' => 0, 'initiative_bonus' => 0, 'perception_bonus' => 0],
    ]);
    $character = new CharacterStateService(
      $db, $this->createMock(AccountProxyInterface::class), $effects,
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class)
    );
    $save = new \ReflectionMethod($character, 'saveState');
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $save->invoke($character, '40', ['type' => 'npc', 'basicInfo' => ['name' => 'Guide']], $row);
    $persisted = json_decode($db->select('dc_campaign_characters', 'c')->fields('c', ['state_data'])
      ->condition('id', 40)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($identity as $key => $value) {
      $this->assertSame($value, $persisted[$key]);
    }
    try {
      $save->invoke($character, '40', ['type' => 'npc', 'content_id' => 'other'], $row);
      $this->fail('A state write must not replace actor identity.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_identity_change_forbidden:content_id', $exception->getMessage());
    }
    $this->assertSame('guide', json_decode($db->select('dc_campaign_characters', 'c')
      ->fields('c', ['state_data'])->condition('id', 40)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR)['content_id']);
  }

  public function testGenericNpcSpawnUsesAuthorityAndRejectsUnverifiedSources(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $access = $this->createMock(\Drupal\dungeoncrawler_content\Access\CampaignAccessCheck::class);
    $access->method('access')->willReturn(\Drupal\Core\Access\AccessResult::allowed());
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $controller = new \Drupal\dungeoncrawler_content\Controller\CampaignEntityController(
      $db, $access, $authorization,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\HazardService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore::class),
      $principal, $this->createMock(\Drupal\dungeoncrawler_content\Service\NativeHexMovementService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\RoomStateService::class),
      $this->storylineDetailsProcessor($db, $authorization)
    );
    $request = static fn(array $changes = []): \Symfony\Component\HttpFoundation\Request =>
      new \Symfony\Component\HttpFoundation\Request([], [], [], [], [], [], json_encode(array_replace([
        'type' => 'npc', 'instanceId' => 'custom', 'locationType' => 'room',
        'locationRef' => 'room', 'stateData' => ['name' => 'Custom', 'hp' => 8, 'maxHp' => 8],
      ], $changes), JSON_THROW_ON_ERROR));
    $this->assertSame(201, $controller->spawnEntity(4, $request())->getStatusCode());
    $this->assertSame(409, $controller->spawnEntity(4, $request())->getStatusCode());
    $this->assertSame(409, $controller->spawnEntity(4, $request(['instanceId' => 'guide']))->getStatusCode());
    $this->assertSame(409, $controller->spawnEntity(4, $request(['instanceId' => 'other', 'characterId' => 17]))->getStatusCode());
    $this->assertSame(400, $controller->spawnEntity(4, $request(['instanceId' => 'other', 'stateData' => ['name' => 'Other', 'content_id' => 'guide']]))->getStatusCode());
    $this->assertSame(400, $controller->spawnEntity(4, $request(['instanceId' => 'other', 'stateData' => ['name' => 'Other', '_campaign_identity' => ['explicit_clone' => TRUE]]]))->getStatusCode());
    $this->assertSame(400, $controller->spawnEntity(4, $request(['instanceId' => 'other', 'stateData' => ['name' => 'Other', 'source_canonical_actor_version' => '1.0.0']]))->getStatusCode());
    $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
  }

  public function testPlayerSourceResolutionDoesNotTreatOwnedFollowerAsThePlayer(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-player', 'campaign_id' => 0, 'instance_id' => 'hero',
      'name' => 'Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 18, 'uuid' => 'runtime-player', 'campaign_id' => 4, 'instance_id' => 'hero-runtime',
      'source_character_id' => 17, 'name' => 'Hero', 'type' => 'pc',
      'character_data' => '{}', 'state_data' => '{"source_canonical_actor_id":"hero"}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 19, 'uuid' => 'runtime-follower', 'campaign_id' => 4, 'instance_id' => 'familiar-17',
      'source_character_id' => 17, 'name' => 'Familiar', 'type' => 'npc', 'role' => 'familiar',
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $match = (new CampaignActorIdentityResolver($db))->findBySource(4, 'hero');
    $this->assertSame(18, (int) $match['id']);
  }

  public function testMissingFollowerUsesActorAuthorityAndIsIdempotent(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-player', 'campaign_id' => 0, 'instance_id' => 'hero',
      'name' => 'Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 18, 'uuid' => 'campaign-player', 'campaign_id' => 4, 'instance_id' => 'campaign-hero',
      'source_character_id' => 17, 'name' => 'Campaign Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 19, 'uuid' => 'other-player', 'campaign_id' => 5, 'instance_id' => 'other-hero',
      'name' => 'Other Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 20, 'uuid' => 'another-campaign-player', 'campaign_id' => 4, 'instance_id' => 'another-hero',
      'source_character_id' => 17, 'name' => 'Another Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $sync = new class($db, $this->createMock(FollowerSubsystemService::class), NULL, NULL, NULL, NULL, $this->storylineDetailsProcessor($db, $authorization), $principal) extends CampaignCharacterRuntimeSyncService {
      public function materialize(int $owner, string $instance_id = 'familiar-17', array $metadata = [], int $runtime_owner = 18): array {
        return $this->materializeMissingFollowerRuntimeRecord(4, $instance_id, ['familiar'], 'Familiar', $owner, ['metadata' => $metadata], $runtime_owner);
      }
    };
    $row = $sync->materialize(17, 'familiar-17', [
      'stats' => ['maxHp' => 18, 'currentHp' => 7, 'ac' => 15],
      'traits' => ['brave'],
    ]);
    $this->assertSame(0, (int) $row['source_character_id']);
    $this->assertSame([18, 7, 15], [(int) $row['hp_max'], (int) $row['hp_current'], (int) $row['armor_class']]);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['brave'], $state['traits']);
    $this->assertTrue($state['_campaign_identity']['explicit_clone']);
    $this->assertSame('campaign_follower', $state['_campaign_identity']['scope']);
    $this->assertSame(18, $state['_campaign_owner_actor_id']);
    $this->assertSame(18, json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR)['_campaign_owner_actor_id']);
    $existing = $sync->materialize(17, 'familiar-17', ['traits' => ['different']]);
    $this->assertSame($row['id'], $existing['id']);
    $this->assertSame(['brave'], json_decode($existing['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['traits']);
    try {
      $sync->materialize(17, 'familiar-17', [], 20);
      $this->fail('Two campaign actors with the same source cannot share a follower.');
    }
    catch (\DomainException $e) {
      $this->assertSame('campaign_follower_identity_conflict:familiar-17', $e->getMessage());
    }
    $campaign_follower = $sync->materialize(18, 'familiar-18');
    $this->assertSame(0, (int) $campaign_follower['source_character_id']);
    $this->assertSame(4, (int) $campaign_follower['campaign_id']);
    $this->assertSame($campaign_follower['id'], $sync->materialize(18, 'familiar-18')['id']);
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame($row['id'], $sync->materialize(18)['id']);
    try {
      $sync->materialize(19, 'familiar-19', [], 19);
      $this->fail('A follower owner from another campaign must be rejected.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('actor_campaign_follower_owner_missing:familiar-19', $e->getMessage());
    }
  }

  public function testCampaignFollowerOwnerIdentitySurvivesActorEdits(): void {
    $current = ['_campaign_owner_actor_id' => 18, 'name' => 'Familiar'];
    $this->assertSame(
      ['name' => 'Renamed', '_campaign_owner_actor_id' => 18],
      CampaignActorIdentityResolver::preserveRuntimeIdentity($current, ['name' => 'Renamed'])
    );
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('campaign_actor_identity_change_forbidden:_campaign_owner_actor_id');
    CampaignActorIdentityResolver::preserveRuntimeIdentity($current, ['_campaign_owner_actor_id' => 20]);
  }

  public function testFollowerCloneUsesActorAuthorityAcrossScopes(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-player', 'campaign_id' => 0, 'instance_id' => 'hero',
      'uid' => 9, 'name' => 'Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $authority = $this->storylineDetailsProcessor($db, $authorization);
    $sync = new class($db, $this->createMock(FollowerSubsystemService::class), NULL, NULL, NULL, NULL, $authority, $principal) extends CampaignCharacterRuntimeSyncService {
      public function materialize(): array {
        return $this->materializeMissingFollowerRuntimeRecord(4, 'familiar-17', ['familiar'], 'Familiar', 17, [], 18);
      }
    };
    $source = $sync->materialize();
    $resolver = new class($db, $this->createMock(CharacterRepository::class), $this->createMock(InstitutionMembershipService::class), $this->createMock(FollowerSubsystemService::class), $this->createMock(\Drupal\Component\Datetime\TimeInterface::class), $this->createMock(CampaignMembershipService::class), $authority, $principal) extends CampaignCharacterRuntimeResolverService {
      public function cloneFollower(int $campaign_id, array $source): int {
        $transaction = $this->database->startTransaction();
        try {
          return $this->upsertFollowerCloneRow($campaign_id, $source, 17, 100);
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
      }
    };
    $campaign_id = $resolver->cloneFollower(5, $source);
    $edited_state = json_decode($source['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $edited_state['description'] = 'Campaign edit';
    $db->update('dc_campaign_characters')->fields([
      'name' => 'Renamed Familiar',
      'hp_current' => 0,
      'state_data' => json_encode($edited_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $campaign_id)->execute();
    $this->assertSame($campaign_id, $resolver->cloneFollower(5, $source));
    $edited = $db->select('dc_campaign_characters', 'c')->fields('c', ['name', 'hp_current', 'state_data'])->condition('id', $campaign_id)->execute()->fetchAssoc();
    $this->assertSame('Renamed Familiar', $edited['name']);
    $this->assertSame(0, (int) $edited['hp_current']);
    $this->assertSame('Campaign edit', json_decode($edited['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['description']);
    $library_id = $resolver->cloneFollower(0, $source);
    $this->assertNotSame((int) $source['id'], $campaign_id);
    $this->assertNotSame($campaign_id, $library_id);
    $clone = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $campaign_id)->execute()->fetchAssoc();
    $this->assertSame(17, (int) $clone['source_character_id']);
    $this->assertSame(0, (int) $clone['version']);
    $this->assertSame('owner', json_decode($clone['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['_campaign_identity']['source_character_id_role']);
    $this->assertSame(1, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());

    $forged_state = json_decode($clone['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $forged_state['_campaign_identity']['source_character_id_role'] = 'source';
    $transaction = $db->startTransaction();
    try {
      $authority->refreshFollowerActor($clone['uuid'], (int) $clone['version'], 5, [
        'role' => $clone['role'],
        'state_data' => json_encode($forged_state, JSON_THROW_ON_ERROR),
        'character_data' => $clone['character_data'],
      ], $principal);
      $this->fail('Follower refresh must reject a forged owner identity.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_identity_change_forbidden:_campaign_identity', $exception->getMessage());
    }
    finally {
      $transaction->rollBack();
    }
    $this->assertSame($clone['state_data'], $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['state_data'])->condition('id', $campaign_id)->execute()->fetchField());
    $db->update('dc_campaign_characters')->fields(['name' => 'Changed Source'])->condition('id', $source['id'])->execute();
    $this->assertSame($campaign_id, $resolver->cloneFollower(5, $source));
    $this->assertSame('Renamed Familiar', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', $campaign_id)->execute()->fetchField());
  }

  public function testFollowerSelectionUsesOwnerAndExactInstanceNotName(): void {
    $db = $this->database();
    foreach ([[21, 17, 'pet-a'], [22, 17, 'pet-b'], [23, 18, 'pet-c']] as [$id, $owner, $instance]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => 4, 'instance_id' => $instance, 'source_character_id' => $owner,
        'name' => 'Familiar', 'type' => 'npc', 'role' => 'familiar', 'character_data' => '{}', 'state_data' => '{}',
      ])->execute();
    }
    $resolver = new class($db, $this->createMock(CharacterRepository::class), $this->createMock(InstitutionMembershipService::class), $this->createMock(FollowerSubsystemService::class), $this->createMock(\Drupal\Component\Datetime\TimeInterface::class), $this->createMock(CampaignMembershipService::class)) extends CampaignCharacterRuntimeResolverService {
      public function candidates(bool $library): array {
        $signals = ['instance_ids' => ['pet-a', 'pet-b', 'pet-c'], 'content_ids' => [], 'display_names' => ['Familiar'], 'roles' => []];
        $rows = $library
          ? $this->loadSourceFollowerRowsForCanonicalLibraryClone($signals, 17)
          : $this->loadSourceFollowerRowsForClone(4, $signals, 17);
        return $library ? $this->selectBestFollowerRowsAcrossCampaigns($rows) : $this->selectBestFollowerRowsForClone(4, $rows);
      }
    };
    $ids = array_column($resolver->candidates(FALSE), 'instance_id');
    sort($ids);
    $this->assertSame(['pet-a', 'pet-b'], $ids);
    $this->assertSame([], $resolver->candidates(TRUE));
  }

  public function testFollowerLibrarySelectionUsesExplicitScopeAndRejectsAmbiguity(): void {
    $db = $this->database();
    $resolver = new class($db, $this->createMock(CharacterRepository::class), $this->createMock(InstitutionMembershipService::class), $this->createMock(FollowerSubsystemService::class), $this->createMock(\Drupal\Component\Datetime\TimeInterface::class), $this->createMock(CampaignMembershipService::class)) extends CampaignCharacterRuntimeResolverService {
      public function select(array $rows, ?int $campaign = NULL): array {
        return $this->selectBestFollowerRowsAcrossCampaigns($rows, $campaign);
      }
    };
    $library = ['id' => 1, 'campaign_id' => 0, 'instance_id' => 'pet'];
    $first = ['id' => 2, 'campaign_id' => 4, 'instance_id' => 'pet', 'portrait' => 'portrait'];
    $second = ['id' => 3, 'campaign_id' => 5, 'instance_id' => 'pet', 'updated' => 999];
    $this->assertSame([$library], $resolver->select([$first, $second, $library]));
    $this->assertSame([$first], $resolver->select([$first, $second, $library], 4));
    $this->assertSame([$library], $resolver->select([$second, $library], 4));
    $this->assertSame([$first], $resolver->select([$first]));
    try {
      $resolver->select([$first, $second]);
      $this->fail('Different campaign copies cannot be ranked without a source scope.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('campaign_follower_source_ambiguous:pet', $exception->getMessage());
    }
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('campaign_follower_source_ambiguous:pet');
    $resolver->select([$second], 4);
  }

  public function testLibrarySynchronizationAllowsCharactersWithoutFollowers(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-player', 'campaign_id' => 0, 'instance_id' => 'hero',
      'uid' => 9, 'name' => 'Hero', 'type' => 'pc', 'status' => 1,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturn(['updated' => FALSE]);
    $resolver = new CampaignCharacterRuntimeResolverService(
      $db, $this->createMock(CharacterRepository::class),
      $this->createMock(InstitutionMembershipService::class), $followers,
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(CampaignMembershipService::class)
    );
    $this->assertSame([], $resolver->ensureCanonicalLibraryFollowerDataset(17));
    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"follower_actor_records":{"familiar":{"state":{"metadata":{"display_name":"Pet"}}}}}',
    ])->condition('id', 17)->execute();
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('campaign_follower_instance_required:17');
    $resolver->ensureCanonicalLibraryFollowerDataset(17);
  }

  public function testRuntimeSelectionPrefersExactCampaignPcIdentity(): void {
    $db = $this->database();
    foreach ([
      [20, NULL, 'campaign-hero', 1],
      [24, 20, 'pc-4-20', 5],
    ] as [$id, $source, $instance, $updated]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => 4, 'source_character_id' => $source,
        'instance_id' => $instance, 'name' => $instance, 'type' => 'pc',
        'character_data' => '{}', 'state_data' => '{}', 'updated' => $updated,
      ])->execute();
    }
    $resolver = new CampaignCharacterRuntimeResolverService(
      $db, $this->createMock(CharacterRepository::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FollowerSubsystemService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(CampaignMembershipService::class),
    );
    $this->assertSame(20, (int) $resolver->loadRuntimeRecord(4, 20)['id']);
  }

  public function testLibrarySynchronizationRejectsCampaignFollowers(): void {
    $resolver = new CampaignCharacterRuntimeResolverService(
      $this->database(), $this->createMock(CharacterRepository::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(FollowerSubsystemService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(CampaignMembershipService::class),
    );
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('campaign_followers_cannot_be_published');
    $resolver->ensureCanonicalLibraryFollowerDataset(17, 4);
  }

  public function testStarterNpcUsesExactCanonicalSourceAndActorAuthority(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"name":"Guide","canonical_actor_version":"1.0.0","backstory":"Canonical history"}',
      'state_data' => '{"source_fact":"preserved"}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.storyline_realization_service', new StorylineRealizationService($db));
    $container->set('dungeoncrawler_content.actor_command_processor', $this->storylineDetailsProcessor($db, $authorization));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    $initialization = (new \ReflectionClass(\Drupal\dungeoncrawler_content\Service\CampaignInitializationService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty($initialization, 'database'))->setValue($initialization, $db);
    $create = new \ReflectionMethod($initialization, 'createStarterNpcActor');
    $fields = [
      'instance_id' => 'npc_guide', 'character_data' => '{"name":"Guide","level":1}',
      'state_data' => '{"content_id":"guide","quests":[{"quest_id":"search"}],"stats":{"currentHp":9,"maxHp":12,"ac":14}}',
      'name' => 'Guide', 'level' => 1, 'hp_current' => 9, 'hp_max' => 12, 'armor_class' => 14,
      'position_q' => 3, 'position_r' => 2, 'position_h3' => '8e754e64b8ae8df',
      'last_room_id' => 'room', 'location_type' => 'room', 'location_ref' => 'room',
      'is_active' => 1, 'joined' => 100, 'updated' => 100,
    ];
    $transaction = $db->startTransaction();
    try {
      $id = $create->invoke($initialization, 4, 'npc_guide', $fields, $principal);
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc();
      $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(17, (int) $row['source_character_id']);
      $this->assertSame('npc_guide', $state['content_id']);
      $this->assertSame('preserved', $state['source_fact']);
      $this->assertSame('search', $state['quests'][0]['quest_id']);
      $this->assertSame($state['stats']['currentHp'], (int) $row['hp_current']);
      $this->assertSame($state['stats']['maxHp'], (int) $row['hp_max']);
      $this->assertSame($state['stats']['ac'], (int) $row['armor_class']);
      $this->assertSame('Canonical history', json_decode($row['character_data'], TRUE)['backstory']);
      $this->assertSame('room', $row['location_ref']);
      $this->assertSame('npc_guide', (new CampaignActorIdentityResolver($db))->findBySource(4, 'npc_guide', TRUE)['instance_id']);
      $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
      $this->assertSame(['npc_guide'], (new StorylineRealizationService($db))
        ->realizeStorylineNpcs(4, $this->storyline('npc_guide', 'Guide')));
      $this->assertSame(1, (int) $db->select('dc_campaign_characters', 'c')
        ->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
      $transaction->rollBack();
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testStarterNpcRejectsDraftAndVersionlessSources(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'draft_library',
      'character_data' => '{"canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
    ])->execute();
    $service = new StorylineRealizationService($db);
    $transaction = $db->startTransaction();
    try {
      foreach ([
        ['lifecycle_state' => 'draft_library', 'character_data' => '{"canonical_actor_version":"1.0.0"}'],
        ['lifecycle_state' => 'canonical_template', 'character_data' => '{}'],
      ] as $fields) {
        $db->update('dc_campaign_characters')->fields($fields)->condition('id', 17)->execute();
        try {
          $service->prepareCanonicalCampaignActor(4, 'npc_guide', 'npc_guide');
          $this->fail('An unpublished actor must not be instantiated.');
        }
        catch (\OutOfBoundsException $exception) {
          $this->assertSame('published_actor_not_found:npc_guide', $exception->getMessage());
        }
      }
      $db->update('dc_campaign_characters')->fields([
        'lifecycle_state' => 'canonical_template',
        'character_data' => '{"canonical_actor_version":"1.0.0"}',
      ])->condition('id', 17)->execute();
      $this->assertSame(17, $service->prepareCanonicalCampaignActor(4, 'npc_guide', 'npc_guide')['source_character_id']);
    }
    finally {
      $transaction->rollBack();
    }
  }

  public function testRoomMaterializationEnforcesActorAuthorityForLegacyRoom(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->schema()->createTable('dc_campaign_storylines', dungeoncrawler_content_schema()['dc_campaign_storylines']);
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, source_room_id TEXT)');
    $db->insert('dc_campaign_districts')->fields(['campaign_id' => 4, 'room_id' => 'room-1', 'source_room_id' => NULL])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'character_data' => '{"name":"Guide","canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
    ])->execute();
    $storyline = $this->storyline('guide', 'Guide');
    $storyline['storyline_data']['contacts'][0]['relationship_state']['runtime_materialization'] = [
      'required_before_activation' => TRUE, 'canonical_location_id' => 'room-1',
    ];
    $encoded = json_encode($storyline['storyline_data'], JSON_THROW_ON_ERROR);
    $db->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 4, 'storyline_id' => 'story', 'name' => 'Story', 'storyline_data' => $encoded,
    ])->execute();
    $allowed = FALSE;
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static function (int $campaign, int $uid) use (&$allowed): bool {
      return $allowed && $campaign === 4 && $uid === 9;
    });
    $principal = $this->createMock(AccountProxyInterface::class);
    $principal->method('id')->willReturn(9);
    $realization = new StorylineRealizationService($db, NULL, NULL, $this->storylineDetailsProcessor($db, $authorization));
    $logger = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(\Drupal\Core\Logger\LoggerChannelInterface::class));
    $manager = new StorylineManagerService(
      $db, $logger, $this->createMock(\Drupal\Component\Uuid\UuidInterface::class),
      $this->createMock(CampaignStateService::class), $this->createMock(StateValidationService::class), $realization
    );
    $container = new ContainerBuilder();
    $container->set('current_user', $principal);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      try {
        $manager->ensureRoomRuntimeMaterializationContractsResolved(4, 'room-1');
        $this->fail('A non-member cannot create a campaign actor.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('actor_not_found', $exception->getMessage());
      }
      $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
      $this->assertSame($encoded, $db->query('SELECT storyline_data FROM {dc_campaign_storylines}')->fetchField());
      $allowed = TRUE;
      $this->assertSame(['guide'], $manager->ensureRoomRuntimeMaterializationContractsResolved(4, 'room-1'));
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
      $this->assertSame('room-1', $row['location_ref']);
      $this->assertSame(8, (int) $row['uid']);
      $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
      $stored = json_decode($db->query('SELECT storyline_data FROM {dc_campaign_storylines}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('npc_guide', $stored['contacts'][0]['runtime_entity_id']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testRolledBackRealizationDoesNotStartSheetWorker(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(4, 'new-guide', $this->callback(static fn(array $seed): bool => ($seed['instance_id'] ?? NULL) === 'npc_new-guide'), FALSE);
    $sheets->expects($this->never())->method('launchDetachedWorker');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $transaction = $db->startTransaction();
    $service->realizeStorylineNpcs(4, $this->storyline('new-guide', 'Guide'));
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->countQuery()->execute()->fetchField());
  }

  public function testCommittedRealizationStartsSheetWorkerAfterCommit(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(4, 'new-guide', $this->callback(static fn(array $seed): bool => ($seed['instance_id'] ?? NULL) === 'npc_new-guide'), FALSE);
    $sheets->expects($this->once())->method('launchDetachedWorker');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $transaction = $db->startTransaction();
    $service->realizeStorylineNpcs(4, $this->storyline('new-guide', 'Guide'));
    unset($transaction);
  }

  public function testLaterStorylinePreservesPlayedActor(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'role' => 'broker', 'lifecycle_state' => 'campaign_npc',
      'status' => 1, 'level' => 5, 'hp_current' => 2, 'hp_max' => 28,
      'location_type' => 'room', 'location_ref' => 'other-room',
      'state_data' => '{"content_id":"guide","description":"Lived history","stats":{"currentHp":2}}',
      'character_data' => '{"inventory":["original-key"]}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $service = new StorylineRealizationService($db);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Conflicting new narrative'));
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Conflicting new narrative'));
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $this->assertSame($before, $after);
  }

  public function testExistingCampaignActorNeedsNoSourceVersionForReuse(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'campaign_npc',
      'status' => 1, 'hp_current' => 0,
      'state_data' => '{"content_id":"guide","stats":{"currentHp":0}}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $storyline = $this->storyline('guide', 'Story');
    $storyline['storyline_data']['metadata'] = [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [],
    ];
    $service = new StorylineRealizationService($db);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline));
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());

  }

  public function testExistingCampaignNpcDefinitionIsNotOverwritten(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'id' => 1, 'campaign_id' => 4, 'content_type' => 'npc', 'content_id' => 'guide',
    ])->execute();
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->never())->method('enqueueNpcSheetGeneration');
    $service = new StorylineRealizationService($db, $sheets);
    $this->expectExceptionMessage('existing campaign NPC definition');
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema()['dc_campaign_characters'];
    $schema['fields']['uuid']['default'] = 'runtime-test-uuid';
    unset($schema['unique keys']['uuid']);
    $db->schema()->createTable('dc_campaign_characters', $schema);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('INSERT INTO {dc_campaigns} (id) VALUES (4), (5)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, content_type TEXT, content_id TEXT)');
    return $db;
  }

  private function realizationWithActorAuthority(Connection $db, ?NpcSheetGenerationService $sheets = NULL): StorylineRealizationService {
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      if (!$db->schema()->tableExists($name)) {
        $db->schema()->createTable($name, $schema);
      }
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    return new StorylineRealizationService($db, $sheets, NULL, $this->storylineDetailsProcessor($db, $authorization), $principal);
  }

  private function storyline(string $id, string $notes): array {
    return ['storyline_data' => ['contacts' => [[
      'entity_type' => 'campaign_npc', 'entity_id' => $id,
      'display_name' => 'Guide', 'notes' => $notes,
    ]]]];
  }

}
