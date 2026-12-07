<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\dungeoncrawler_content\Controller\HexMapController;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\ActorRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\CoordinatorRuntimeReadService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\RoomRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\RuntimeBootstrapService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService
 * @group dungeoncrawler_content
 */
class CampaignCharacterRuntimeSyncServiceTest extends UnitTestCase {

  public function testPublishedActorDoesNotEnterNpcGeneration(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('select');
    $generation = $this->createMock(NpcSheetGenerationService::class);
    $generation->expects($this->never())->method('enqueueNpcSheetGeneration');
    $portrait = $this->createMock(CharacterPortraitGenerationService::class);
    $portrait->expects($this->never())->method('generatePortrait');
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class), $generation, $portrait) extends CampaignCharacterRuntimeSyncService {
      public function generate(array $state): void {
        $this->ensureRuntimeNpcGenerationPipeline(9, ['instance_id' => 'placed-actor'], $state, 'actor');
      }
    };
    $spawn = [
      'room_id' => 'room',
      'placement_instance_id' => 'placement',
    ];
    $sync->generate(['_spawn' => $spawn]);
  }

  public function testRuntimeOnlyNpcStillEntersGeneration(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('insert');
    $generation = $this->createMock(NpcSheetGenerationService::class);
    $generation->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(9, 'runtime-actor', $this->callback(static fn(array $seed): bool =>
        $seed['instance_id'] === 'runtime-actor' && $seed['content_id'] === 'actor'
      ));
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class), $generation) extends CampaignCharacterRuntimeSyncService {
      public function generate(): void {
        $this->ensureRuntimeNpcGenerationPipeline(9, ['instance_id' => 'runtime-actor', 'name' => 'Actor'], [], 'actor');
      }
    };
    $sync->generate();
  }

  public function testSourceLinkedNpcDoesNotGenerateAnotherSheet(): void {
    $generation = $this->createMock(NpcSheetGenerationService::class);
    $generation->expects($this->never())->method('enqueueNpcSheetGeneration');
    $sync = new class($this->createMock(Connection::class), $this->createMock(FollowerSubsystemService::class), $generation) extends CampaignCharacterRuntimeSyncService {
      public function generate(): void {
        $this->ensureRuntimeNpcGenerationPipeline(9, [
          'instance_id' => 'actor', 'name' => 'Actor', 'source_character_id' => 42,
        ], [], 'actor');
      }
    };
    $sync->generate();
  }

  public function testRuntimeContentIdentityIsExactAndInvalidValuesFail(): void {
    $sync = new class($this->createMock(Connection::class), $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function contentId(array $state): string {
        return $this->resolvePersistedNpcContentId(['id' => 3, 'instance_id' => 'npc_guide'], $state, [], 9);
      }
    };
    $this->assertSame('npc_guide', $sync->contentId(['content_id' => 'npc_guide']));
    $this->assertSame('guide', $sync->contentId(['content_id' => 'guide']));
    $this->assertSame('npc_guide', $sync->contentId([]));
    $this->expectExceptionMessage('campaign_actor_content_id_invalid:9:3');
    $sync->contentId(['content_id' => '']);
  }

  public function testPublishedNpcPlacementsWithSameDefinitionKeepTheirIdentities(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, name TEXT, portrait TEXT, state_data TEXT, character_data TEXT, uid INTEGER, source_character_id INTEGER, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, position_q INTEGER, position_r INTEGER, position_h3 TEXT, location_ref TEXT, location_type TEXT, type TEXT)');
    foreach ([['a', 1], ['b', 2]] as $index => [$id, $q]) {
      $database->insert('dc_campaign_characters')->fields([
        'id' => $index + 1, 'campaign_id' => 9, 'instance_id' => $id,
        'name' => 'Guard', 'type' => 'npc', 'location_type' => 'room',
        'location_ref' => 'room', 'position_q' => $q, 'position_r' => 0,
        'position_h3' => 'cell-' . $id, 'character_data' => '{"stats":{"currentHp":12,"maxHp":20,"ac":12}}',
        'hp_current' => 0, 'hp_max' => 20, 'armor_class' => 17,
        'state_data' => json_encode([
          'content_id' => 'guard', 'hidden' => $id === 'a', 'detected' => FALSE,
          '_spawn' => ['room_id' => 'room', 'placement_instance_id' => $id, 'orientation' => 3],
        ]),
      ])->execute();
    }
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function syncNpc(array $payload): array {
        return $this->syncActiveRoomNpcEntities($payload, 9, 'room');
      }
      protected function resolveActiveRoomReferences(array $dungeon_payload, int $campaign_id, string $active_room_id): array {
        return [$active_room_id];
      }
      protected function ensurePersistentNpcRuntimeIdentity(array $record, int $campaign_id, array $dungeon_payload): array {
        return [$record, json_decode($record['state_data'], TRUE), $record['instance_id'], 'guard'];
      }
      protected function syncRuntimeActorInstitutionMemberships(int $campaign_id, string $actor_type, string $instance_id, array $actor_data): void {}
      protected function ensureRuntimeNpcGenerationPipeline(int $campaign_id, array $record, array $state, string $content_id): void {}
      protected function resolveRoomNpcPlacement(array $dungeon_payload, string $room_id, array $record, array $occupied): array {
        return ['q' => (int) $record['position_q'], 'r' => (int) $record['position_r']];
      }
      protected function resolvePlacementRoomAndH3(array $dungeon_payload, string $preferred_room_id, array $placement, string $context): array {
        return ['room_id' => $preferred_room_id, 'h3_index_res14' => 'cell-' . $placement['q']];
      }
      protected function persistRuntimePlacement(int $record_id, int $campaign_id, string $room_id, array $placement): void {}
    };
    $entities = [];
    foreach (['b', 'a'] as $id) {
      $entities[] = [
        'entity_type' => 'npc', 'instance_id' => $id,
        'entity_ref' => ['content_id' => 'guard'],
        'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0]],
        'state' => ['metadata' => ['display_name' => 'Guard'] + ($id === 'b' ? ['stats' => ['currentHp' => 3]] : [])]
          + ($id === 'b' ? ['hit_points' => ['current' => 3, 'max' => 20]] : []),
      ];
    }
    $result = $sync->syncNpc(['active_room_id' => 'room', 'entities' => $entities]);
    $by_id = array_column($result['entities'], NULL, 'instance_id');
    self::assertCount(2, $by_id);
    self::assertSame(1, $by_id['a']['placement']['hex']['q']);
    self::assertSame(2, $by_id['b']['placement']['hex']['q']);
    self::assertSame(1, $by_id['a']['state']['metadata']['campaign_character_id']);
    self::assertSame(2, $by_id['b']['state']['metadata']['campaign_character_id']);
    self::assertSame(['currentHp' => 0, 'maxHp' => 20, 'ac' => 17], $by_id['a']['state']['metadata']['stats']);
    self::assertSame(['currentHp' => 3, 'maxHp' => 20, 'ac' => 17], $by_id['b']['state']['metadata']['stats']);
    self::assertSame(3, $by_id['a']['placement']['facing']);
    self::assertFalse(RoomStateService::shouldShowEntity($by_id['a']));
    self::assertTrue(RoomStateService::shouldShowEntity($by_id['b']));

    $database->update('dc_campaign_characters')->fields(['hp_current' => 6])->condition('id', 1)->execute();
    $result = $sync->syncNpc(['active_room_id' => 'room', 'entities' => $result['entities']]);
    $by_id = array_column($result['entities'], NULL, 'instance_id');
    self::assertSame(6, $by_id['a']['state']['metadata']['stats']['currentHp']);
    self::assertSame(3, $by_id['b']['state']['metadata']['stats']['currentHp']);

    $result = $sync->syncNpc(['active_room_id' => 'room', 'entities' => []]);
    $by_id = array_column($result['entities'], NULL, 'instance_id');
    self::assertSame(3, $by_id['a']['placement']['facing']);
    self::assertSame(['currentHp' => 6, 'maxHp' => 20, 'ac' => 17], $by_id['a']['state']['metadata']['stats']);
    self::assertFalse(RoomStateService::shouldShowEntity($by_id['a']));
    self::assertTrue(RoomStateService::shouldShowEntity($by_id['b']));

    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"guard"}',
    ])->condition('campaign_id', 9)->execute();
    $result = $sync->syncNpc(['active_room_id' => 'room', 'entities' => $entities]);
    $by_id = array_column($result['entities'], NULL, 'instance_id');
    self::assertCount(2, $by_id);
    self::assertSame(1, $by_id['a']['state']['metadata']['campaign_character_id']);
    self::assertSame(2, $by_id['b']['state']['metadata']['campaign_character_id']);
  }

  public function testNativeReadDoesNotRelocateNpc(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 9, 'room_id' => 'room',
      'layout_data' => '{"metadata":{"campaign_source":{"h3_normalization":"native_h3_level_space"}},"hexes":[]}',
    ])->execute();
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, name TEXT, portrait TEXT, state_data TEXT, character_data TEXT, uid INTEGER, source_character_id INTEGER, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, position_q INTEGER, position_r INTEGER, position_h3 TEXT, location_ref TEXT, location_type TEXT, last_room_id TEXT, type TEXT, updated INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 9, 'instance_id' => 'npc', 'name' => 'NPC', 'type' => 'npc',
      'state_data' => '{}', 'character_data' => '{}', 'position_q' => 1, 'position_r' => 0,
      'position_h3' => 'cell-old', 'location_type' => 'room', 'location_ref' => 'room', 'last_room_id' => 'room',
    ])->execute();
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function syncNpc(array $payload, bool $preserve): array {
        return $this->syncActiveRoomNpcEntities($payload, 9, 'room', [], $preserve);
      }
      protected function resolveActiveRoomReferences(array $dungeon_payload, int $campaign_id, string $active_room_id): array {
        return [$active_room_id];
      }
      protected function ensurePersistentNpcRuntimeIdentity(array $record, int $campaign_id, array $dungeon_payload): array {
        return [$record, [], $record['instance_id'], 'npc'];
      }
      protected function syncRuntimeActorInstitutionMemberships(int $campaign_id, string $actor_type, string $instance_id, array $actor_data): void {}
      protected function resolveCanonicalUndeadCryptNpcAnchor(string $content_id, string $room_id, array $dungeon_payload): ?array {
        return ['q' => 2, 'r' => 0];
      }
      protected function ensureRuntimeNpcGenerationPipeline(int $campaign_id, array $record, array $state, string $content_id): void {}
      protected function resolveRoomNpcPlacement(array $dungeon_payload, string $room_id, array $record, array $occupied): array {
        return ['q' => $record['position_q'], 'r' => $record['position_r']];
      }
      protected function resolvePlacementRoomAndH3(array $dungeon_payload, string $preferred_room_id, array $placement, string $context): array {
        return ['room_id' => $preferred_room_id, 'h3_index_res14' => 'cell-new'];
      }
    };
    foreach ([[], [[
      'entity_type' => 'npc', 'instance_id' => 'npc',
      'placement' => ['room_id' => 'room', 'hex' => ['q' => 1, 'r' => 0]],
    ]]] as $entities) {
      try {
        $sync->syncNpc(['active_room_id' => 'room', 'entities' => $entities], TRUE);
        self::fail('A native read must not relocate an NPC.');
      }
      catch (\RuntimeException $exception) {
        self::assertStringContainsString('runtime read cannot relocate the actor', $exception->getMessage());
      }
      $stored = $database->select('dc_campaign_characters', 'c')
        ->fields('c', ['position_q', 'position_r', 'position_h3'])
        ->condition('id', 2)->execute()->fetchAssoc();
      self::assertSame([1, 0, 'cell-old'], [(int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3']]);
    }
    $result = $sync->syncNpc(['active_room_id' => 'room', 'entities' => []], FALSE);
    self::assertSame(2, $result['entities'][0]['placement']['hex']['q']);
  }

  public function testNativeReadDoesNotRelocateFollower(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    foreach (['home', 'other'] as $room) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 9, 'room_id' => $room,
        'layout_data' => '{"metadata":{"campaign_source":{"h3_normalization":"native_h3_level_space"}},"hexes":[]}',
      ])->execute();
    }
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, location_type TEXT, location_ref TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, updated INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 9, 'location_type' => 'room', 'location_ref' => 'other',
      'last_room_id' => 'other', 'position_q' => 1, 'position_r' => 0, 'position_h3' => 'cell-old',
    ])->execute();
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->method('resolveRuntimeFollowerProfiles')->willReturn([[
      'instance_id' => 'companion', 'display_name' => 'Companion', 'role' => 'companion',
    ]]);
    $sync = new class($database, $followers) extends CampaignCharacterRuntimeSyncService {
      public array $follower = [
        'id' => 2, 'instance_id' => 'companion', 'source_character_id' => 7,
        'last_room_id' => 'other', 'position_q' => 1, 'position_r' => 0, 'position_h3' => 'cell-old',
      ];
      public function inject(array &$payload, bool $preserve): void {
        $occupied = [];
        $this->injectOwnedRuntimeFollowerEntities($payload, 9, ['id' => 1, 'source_character_id' => 7], [], 'home', 0, 0, $occupied, $preserve);
      }
      protected function resolveFollowerRuntimeRecord(int $campaign_id, string $instance_id, string $role, string $display_name, int $owner_runtime_character_id, int $owner_source_character_id): array {
        return $this->follower;
      }
      protected function enforceFollowerRuntimeRecordIdentity(int $campaign_id, array $follower_record, string $expected_instance_id, int $owner_source_character_id, string $expected_display_name = ''): array {
        return $follower_record;
      }
      protected function syncRuntimeActorInstitutionMemberships(int $campaign_id, string $actor_type, string $instance_id, array $actor_data): void {}
      protected function resolveFollowerRuntimePlacement(array $dungeon_payload, array $follower_runtime_record, string $default_room_id, array $occupied = []): ?array {
        return NULL;
      }
      protected function findAdjacentCompanionHex(array $dungeon_payload, string $room_id, int $owner_q, int $owner_r, array $occupied, bool $allow_owner_fallback = TRUE): array {
        return ['q' => 2, 'r' => 0];
      }
      protected function resolvePlacementRoomAndH3(array $dungeon_payload, string $preferred_room_id, array $placement, string $context): array {
        return ['room_id' => $preferred_room_id, 'h3_index_res14' => 'cell-new'];
      }
    };
    foreach (['other', 'home'] as $room) {
      $sync->follower['last_room_id'] = $room;
      $database->update('dc_campaign_characters')->fields([
        'location_ref' => $room, 'last_room_id' => $room,
      ])->condition('id', 2)->execute();
      $payload = ['campaign_id' => 9, 'active_room_id' => 'home', 'entities' => []];
      try {
        $sync->inject($payload, TRUE);
        self::fail('A native read must not relocate the follower.');
      }
      catch (\RuntimeException $exception) {
        self::assertStringContainsString('runtime read cannot relocate the actor', $exception->getMessage());
      }
      $stored = $database->select('dc_campaign_characters', 'c')
        ->fields('c', ['location_ref', 'position_q', 'position_r', 'position_h3'])
        ->condition('id', 2)->execute()->fetchAssoc();
      self::assertSame([$room, 1, 0, 'cell-old'], [
        $stored['location_ref'], (int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3'],
      ]);
    }
    $sync->follower['last_room_id'] = 'other';
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'other', 'last_room_id' => 'other', 'updated' => 123,
    ])->condition('id', 2)->execute();
    foreach ([[], [[
      'entity_type' => 'npc', 'instance_id' => 'companion',
      'placement' => ['room_id' => 'home', 'hex' => ['q' => 2, 'r' => 0], 'facing' => 3],
      'state' => ['active' => TRUE],
    ]]] as $entities) {
      $payload = [
        'campaign_id' => 9, 'active_room_id' => 'home', 'entities' => $entities,
        'game_state' => ['phase' => 'exploration'],
      ];
      $sync->inject($payload, TRUE);
      if ($entities !== []) {
        self::assertSame('other', $payload['entities'][0]['placement']['room_id']);
        self::assertSame(['q' => 1, 'r' => 0], $payload['entities'][0]['placement']['hex']);
        self::assertSame('cell-old', $payload['entities'][0]['placement']['h3_index_res14']);
        self::assertSame(3, $payload['entities'][0]['placement']['facing']);
        self::assertTrue($payload['entities'][0]['state']['active']);
      }
      else {
        self::assertSame([], $payload['entities']);
      }
      $stored = $database->select('dc_campaign_characters', 'c')
        ->fields('c', ['location_ref', 'position_q', 'position_r', 'position_h3', 'updated'])
        ->condition('id', 2)->execute()->fetchAssoc();
      self::assertSame(['other', 1, 0, 'cell-old', 123], [
        $stored['location_ref'], (int) $stored['position_q'], (int) $stored['position_r'],
        $stored['position_h3'], (int) $stored['updated'],
      ]);
    }
    $payload = ['campaign_id' => 9, 'active_room_id' => 'home', 'entities' => [], 'game_state' => ['phase' => 'encounter']];
    try {
      $sync->inject($payload, TRUE);
      self::fail('An encounter must not use the exploration follower projection.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('runtime read cannot relocate the actor', $exception->getMessage());
    }
    $payload = ['campaign_id' => 9, 'active_room_id' => 'home', 'entities' => []];
    $sync->inject($payload, FALSE);
    self::assertSame('home', $payload['entities'][0]['placement']['room_id']);
    self::assertSame(2, $payload['entities'][0]['placement']['hex']['q']);
  }

  public function testNativeReadDoesNotRelocatePlayerToStaleActiveRoom(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 9,
      'room_id' => 'actual',
      'layout_data' => '{"metadata":{"campaign_source":{"h3_normalization":"native_h3_level_space"}},"hexes":[]}',
    ])->execute();
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, location_ref TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 9, 'location_ref' => 'actual',
      'position_q' => 2, 'position_r' => 3, 'position_h3' => 'cell',
    ])->execute();
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      protected function loadActivePlayerRecords(int $campaign_id): array {
        return [[
          'id' => 1, 'source_character_id' => 7, 'instance_id' => 'hero',
          'location_ref' => 'actual', 'position_q' => 2, 'position_r' => 3, 'position_h3' => 'cell',
        ]];
      }
      protected function syncActiveRoomNpcEntities(array $payload, int $campaign_id, string $room_id, array $context = [], bool $preserve_native_actor_placement = FALSE): array {
        throw new \RuntimeException('npc sync reached');
      }
    };
    $payload = ['active_room_id' => 'stale', 'dungeon_id' => 'old-dungeon', 'rooms' => [], 'entities' => []];
    foreach (['hero', NULL] as $preferred_actor_id) {
      try {
        $sync->syncActiveRoomPlayerEntities($payload, 9, $preferred_actor_id, [], TRUE);
        self::fail('A native read must not relocate the player.');
      }
      catch (\RuntimeException $exception) {
        self::assertStringContainsString('native actor hero', $exception->getMessage());
        self::assertStringContainsString('actual', $exception->getMessage());
        self::assertStringContainsString('stale', $exception->getMessage());
      }
    }

    $bootstrap = $this->createMock(RuntimeBootstrapService::class);
    $bootstrap->method('resolveRuntimeCharacterIdForActor')->willReturn(1);
    $bootstrap->method('loadAuthoritativeDungeonRowForRuntimeRead')->willReturn([
      'id' => 1, 'dungeon_id' => 'old-dungeon', 'dungeon_data' => json_encode($payload),
    ]);
    $graph = $this->createMock(RuntimeGraphAssemblerService::class);
    $graph->method('buildRuntimeGraph')->willReturnCallback(static fn($campaign, $dungeon, $data) => $data);
    $game = $this->createMock(CampaignRuntimeStateStore::class);
    $game->method('loadGameState')->willReturn(['active_room_id' => 'stale']);
    $actors = $this->createMock(ActorRuntimeStateStore::class);
    $actors->method('loadActorEntities')->willReturn([[
      'instance_id' => 'hero', 'entity_type' => 'player_character',
      'placement' => ['room_id' => 'actual', 'hex' => ['q' => 2, 'r' => 3]],
    ]]);
    $rooms = $this->createMock(RoomRuntimeStateStore::class);
    $rooms->method('loadRoomStates')->willReturn([]);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())->method('error')->with(
      self::stringContains('Failed to load coordinator runtime read context'),
      self::callback(static fn(array $context): bool => str_contains($context['@error'], 'native actor hero')),
    );
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $reader = new CoordinatorRuntimeReadService($bootstrap, $graph, $game, $actors, $sync, $rooms, $logger_factory);
    self::assertNull($reader->resolveActionAvailabilityContext(9, 'hero'));
    $runtime_resolver = $this->createMock(CampaignCharacterRuntimeResolverService::class);
    $runtime_resolver->method('loadRuntimeRecord')->willReturn(['instance_id' => 'hero']);
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(HexMapController::class, 'campaignCharacterRuntimeResolver'))->setValue($controller, $runtime_resolver);
    (new \ReflectionProperty(HexMapController::class, 'campaignCharacterRuntimeSync'))->setValue($controller, $sync);
    try {
      (new \ReflectionMethod($controller, 'injectCampaignCharacterEntities'))->invoke(
        $controller, $payload, ['campaign_id' => 9, 'character_id' => 1]
      );
      self::fail('A native map read must not relocate the player.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('native actor hero', $exception->getMessage());
    }
    $stored = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['location_ref', 'position_q', 'position_r', 'position_h3'])
      ->condition('id', 1)->execute()->fetchAssoc();
    self::assertSame(['actual', 2, 3, 'cell'], [
      $stored['location_ref'], (int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3'],
    ]);

    try {
      $sync->syncActiveRoomPlayerEntities($payload, 9, 'hero');
      self::fail('Explicit initialization must retain its existing path.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('npc sync reached', $exception->getMessage());
    }
    $database->update('dc_campaign_districts')->fields(['layout_data' => '{"hexes":[]}'])->condition('room_id', 'actual')->execute();
    try {
      $sync->syncActiveRoomPlayerEntities($payload, 9, 'hero', [], TRUE);
      self::fail('Legacy rooms must retain their existing path.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('npc sync reached', $exception->getMessage());
    }
  }

  public function testFollowerLookupPreservesH3PlacementAtLocalOrigin(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, name TEXT, role TEXT, type TEXT, portrait TEXT, character_data TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, location_type TEXT, location_ref TEXT, last_room_id TEXT, state_data TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 9, 'source_character_id' => 7,
      'instance_id' => 'follower', 'name' => 'Follower', 'role' => 'companion',
      'type' => 'npc', 'position_q' => 0, 'position_r' => 0,
      'position_h3' => 'cell-origin', 'location_type' => 'room', 'location_ref' => 'room', 'last_room_id' => 'room',
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $service = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function lookup(): array {
        return $this->queryFollowerRuntimeRecord(9, ['companion'], 'follower');
      }
      public function placement(array $record): ?array {
        return $this->resolveFollowerRuntimePlacement([
          'rooms' => ['room' => ['hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => 'cell-origin'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => 'cell-other'],
          ]]],
          'entities' => [],
        ], $record, 'room');
      }
    };

    $record = $service->lookup();
    self::assertSame('cell-origin', $record['position_h3'] ?? NULL);
    self::assertSame(['room_id' => 'room', 'placement' => ['q' => 0, 'r' => 0]], $service->placement($record));

    $database->update('dc_campaign_characters')->fields(['last_room_id' => 'stale'])->condition('id', 1)->execute();
    self::assertSame(['room_id' => 'room', 'placement' => ['q' => 0, 'r' => 0]], $service->placement($service->lookup()));
    $database->update('dc_campaign_characters')->fields(['location_ref' => 'other', 'last_room_id' => 'room'])->condition('id', 1)->execute();
    self::assertNull($service->placement($service->lookup()));
    $database->update('dc_campaign_characters')->fields(['location_ref' => 'room'])->condition('id', 1)->execute();

    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"placement":{"room_id":"room","hex":{"q":1,"r":0}}}',
    ])->condition('id', 1)->execute();
    self::assertSame(['room_id' => 'room', 'placement' => ['q' => 0, 'r' => 0]], $service->placement($service->lookup()));

    $database->update('dc_campaign_characters')->fields(['position_h3' => ''])->condition('id', 1)->execute();
    self::assertSame(['room_id' => 'room', 'placement' => ['q' => 1, 'r' => 0]], $service->placement($service->lookup()));
    $database->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', 1)->execute();
    self::assertNull($service->placement($service->lookup()));
  }

  public function testFollowerResolutionNeverReassignsAnotherActor(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, name TEXT, role TEXT, type TEXT, portrait TEXT, character_data TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, location_type TEXT, location_ref TEXT, last_room_id TEXT, state_data TEXT)');
    foreach ([
      ['id' => 1, 'source_character_id' => 10, 'instance_id' => 'first'],
      ['id' => 2, 'source_character_id' => 20, 'instance_id' => 'second'],
    ] as $row) {
      $database->insert('dc_campaign_characters')->fields($row + [
        'campaign_id' => 9, 'name' => 'Same Name', 'role' => 'companion', 'type' => 'npc',
        'state_data' => json_encode(['_campaign_owner_actor_id' => $row['id'] === 1 ? 10 : 20], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $service = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function lookup(string $id, int $owner): array {
        return $this->resolveFollowerRuntimeRecord(9, $id, 'companion', 'Same Name', $owner, $owner);
      }
      public function requireOwner(array $row, string $id, int $owner): array {
        return $this->enforceFollowerRuntimeRecordIdentity(9, $row, $id, $owner);
      }
    };
    $before = $database->query('SELECT total_changes()')->fetchField();
    $this->assertSame([], $service->lookup('missing', 10));
    $this->assertSame(1, (int) $service->requireOwner($service->lookup('first', 10), 'first', 10)['id']);
    try {
      $service->requireOwner($service->lookup('second', 10), 'second', 10);
      $this->fail('A follower owned by another actor must not be reassigned.');
    }
    catch (\DomainException | \UnexpectedValueException $exception) {
      $this->assertSame('campaign_follower_identity_conflict:second', $exception->getMessage());
    }
    $this->assertSame($before, $database->query('SELECT total_changes()')->fetchField());

    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"_campaign_owner_actor_id":101}',
    ])->condition('id', 1)->execute();
    $this->assertSame(1, (int) $service->lookup('first', 101)['id']);
    try {
      $service->lookup('first', 102);
      $this->fail('A follower cannot be used by a different campaign actor with the same source.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_follower_identity_conflict:first', $exception->getMessage());
    }
  }

  /**
   * Native sparse level coordinates must never become actor-local positions.
   */
  public function testSparsePlacementUsesCampaignNativeRoomLocalCoordinates(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, cell_role TEXT, h3_index TEXT, source_q INTEGER, source_r INTEGER, metadata TEXT)');
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 9, 'dungeon_id' => 'site'])->execute();
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 10, 'dungeon_id' => 'other'])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 9,
      'room_id' => 'rotated',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [
          ['q' => 2, 'r' => -1, 'h3_index_res14' => 'cell-a'],
          ['q' => 3, 'r' => -1, 'h3_index_res14' => 'cell-b'],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    foreach ([
      ['id' => 1, 'room_id' => 'rotated', 'h3_index' => 'cell-a', 'source_q' => 20, 'source_r' => 30, 'cell_role' => 'room_hex'],
      ['id' => 2, 'room_id' => 'rotated', 'h3_index' => 'cell-b', 'source_q' => 20, 'source_r' => 31, 'cell_role' => 'room_hex'],
      ['id' => 3, 'room_id' => 'rotated', 'h3_index' => 'cell-a', 'source_q' => 20, 'source_r' => 30, 'cell_role' => 'entry_gateway'],
      ['id' => 4, 'room_id' => 'legacy', 'h3_index' => 'old-cell', 'source_q' => 4, 'source_r' => 5, 'cell_role' => 'room_hex'],
    ] as $row) {
      $database->insert('dungeoncrawler_content_h3_room_cells')
        ->fields($row + ['dungeon_id' => 'site', 'h3_resolution' => 14])->execute();
    }
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'id' => 5, 'dungeon_id' => 'other', 'room_id' => 'rotated', 'h3_resolution' => 14,
      'cell_role' => 'room_hex', 'h3_index' => 'cell-a', 'source_q' => 20, 'source_r' => 30,
    ])->execute();
    $service = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function placement(array $payload, string $room, array $preferred, array $occupied = []): ?array {
        return $this->resolveRoomHexPlacementFromSparseStorage($payload, $room, $preferred, $occupied);
      }
      public function cell(array $payload, string $room, int $q, int $r): string {
        return $this->resolvePlacementH3IndexRes14FromSparseStorage($payload, $room, $q, $r);
      }
      public function entry(array $payload, string $room): ?array {
        return $this->resolveRoomEntryHexCoordinate($payload, $room);
      }
      public function hexes(array $payload, string $room): array {
        return $this->getRoomHexes($payload, $room);
      }
    };
    $payload = ['campaign_id' => 9, 'dungeon_id' => 'site', 'rooms' => []];
    self::assertSame(['q' => 2, 'r' => -1], $service->placement($payload, 'rotated', ['h3_index_res14' => 'cell-a']));
    self::assertSame(['q' => 3, 'r' => -1], $service->placement($payload, 'rotated', ['h3_index_res14' => 'cell-a'], ['2,-1' => TRUE]));
    self::assertSame('cell-a', $service->cell($payload, 'rotated', 2, -1));
    self::assertSame('', $service->cell($payload, 'rotated', 20, 30));
    self::assertCount(2, $service->hexes($payload, 'rotated'));
    self::assertSame(['q' => 2, 'r' => -1], $service->entry($payload, 'rotated'));
    self::assertSame(['q' => 4, 'r' => 5], $service->placement($payload, 'legacy', ['q' => 4, 'r' => 5]));
    self::assertSame('old-cell', $service->cell($payload, 'legacy', 4, 5));

    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, position_q INTEGER, position_r INTEGER, position_h3 TEXT, last_room_id TEXT, location_type TEXT, location_ref TEXT, updated INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 9, 'position_q' => 2, 'position_r' => -1,
      'position_h3' => 'cell-a', 'last_room_id' => 'rotated',
      'location_type' => 'room', 'location_ref' => 'rotated', 'updated' => 1,
    ])->execute();
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      protected function loadActivePlayerRecords(int $campaign_id): array {
        return [[
          'id' => 1, 'source_character_id' => 7, 'instance_id' => 'hero',
          'name' => 'Hero', 'character_data' => '{}', 'position_q' => 2,
          'position_r' => -1, 'position_h3' => 'cell-a', 'location_ref' => 'rotated',
          'hp_current' => 10, 'hp_max' => 10, 'armor_class' => 10,
        ]];
      }
      protected function syncActiveRoomNpcEntities(array $payload, int $campaign_id, string $room_id, array $context = [], bool $preserve_native_actor_placement = FALSE): array {
        return $payload;
      }
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        return [];
      }
    };
    $result = $sync->syncActiveRoomPlayerEntities([
      'dungeon_id' => 'site', 'active_room_id' => 'rotated', 'rooms' => [], 'entities' => [],
    ], 9, 'hero');
    $stored = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_q', 'position_r', 'position_h3', 'location_ref'])
      ->condition('campaign_id', 9)->condition('id', 1)->execute()->fetchAssoc();
    self::assertSame('rotated', $stored['location_ref']);
    self::assertSame(2, (int) $stored['position_q']);
    self::assertSame(-1, (int) $stored['position_r']);
    self::assertSame('cell-a', $stored['position_h3']);
    self::assertSame(['q' => 2, 'r' => -1, 'h3_index_res14' => 'cell-a'], $result['entities'][0]['placement']['hex']);
    $result = $sync->syncActiveRoomPlayerEntities([
      'dungeon_id' => 'site', 'active_room_id' => 'rotated',
      'rooms' => ['rotated' => ['hexes' => [['q' => 3, 'r' => -1, 'h3_index_res14' => 'cell-b']]]],
      'entities' => [],
    ], 9, 'hero');
    self::assertSame(['q' => 2, 'r' => -1, 'h3_index_res14' => 'cell-a'], $result['entities'][0]['placement']['hex']);
    $stored = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_q', 'position_r', 'position_h3'])
      ->condition('campaign_id', 9)->condition('id', 1)->execute()->fetchAssoc();
    self::assertSame([2, -1, 'cell-a'], [(int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3']]);
    $result = $sync->syncActiveRoomPlayerEntities([
      'dungeon_id' => 'site', 'active_room_id' => 'rotated', 'rooms' => [],
      'entities' => [[
        'entity_type' => 'npc', 'instance_id' => 'blocker',
        'placement' => ['room_id' => 'rotated', 'hex' => ['q' => 2, 'r' => -1]],
      ]],
    ], 9, 'hero', [], TRUE);
    self::assertSame(['q' => 2, 'r' => -1, 'h3_index_res14' => 'cell-a'], $result['entities'][1]['placement']['hex']);
    $stored = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_q', 'position_r', 'position_h3'])
      ->condition('campaign_id', 9)->condition('id', 1)->execute()->fetchAssoc();
    self::assertSame([2, -1, 'cell-a'], [(int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3']]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('native room rotated is not indexed in dungeon other');
    $service->hexes(['campaign_id' => 9, 'dungeon_id' => 'other', 'rooms' => []], 'rotated');
  }

  public function testNativeSparseRowsCannotSubstituteForMissingLocalLayout(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, cell_role TEXT, h3_index TEXT, source_q INTEGER, source_r INTEGER, metadata TEXT)');
    foreach (['room_hex', 'entry_gateway'] as $index => $role) {
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'id' => $index + 1, 'dungeon_id' => 'site', 'room_id' => 'missing',
        'h3_resolution' => 14, 'cell_role' => $role, 'h3_index' => 'cell',
        'source_q' => 2, 'source_r' => 3,
        'metadata' => '{"normalization":"native_h3_level_space"}',
      ])->execute();
    }
    $service = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function lookup(string $kind): mixed {
        $payload = ['campaign_id' => 9, 'dungeon_id' => 'site', 'rooms' => []];
        return match ($kind) {
          'placement' => $this->resolveRoomHexPlacementFromSparseStorage($payload, 'missing', ['q' => 2, 'r' => 3], []),
          'cell' => $this->resolvePlacementH3IndexRes14FromSparseStorage($payload, 'missing', 2, 3),
          'entry' => $this->resolveRoomEntryHexCoordinate($payload, 'missing'),
        };
      }
    };
    foreach (['placement', 'cell', 'entry'] as $kind) {
      try {
        $service->lookup($kind);
        self::fail("Native $kind lookup must require its campaign room layout.");
      }
      catch (\RuntimeException $exception) {
        self::assertStringContainsString('missing its authoritative local layout', $exception->getMessage());
      }
    }
  }

  /**
   * Neighbor markers use current actor and combat positions without writes.
   */
  public function testScopedNeighborActorsUseAuthoritativePositionsAndVisibility(): void {
    $base = [
      'type' => 'npc', 'is_active' => 1, 'location_ref' => 'neighbor',
      'position_q' => 1, 'position_r' => 0, 'state_data' => '{}',
    ];
    $rows = [];
    foreach ([
      ['id' => 1, 'instance_id' => 'ordinary', 'name' => 'Ordinary', 'state_data' => '{"inventory":["secret"]}'],
      ['id' => 2, 'instance_id' => 'detected', 'name' => 'Detected', 'state_data' => '{"hidden":true,"detected":true}'],
      ['id' => 3, 'instance_id' => 'root-hidden', 'name' => 'Hidden', 'state_data' => '{"metadata":{"hidden":true},"state":{}}'],
      ['id' => 4, 'instance_id' => 'observer-hidden', 'name' => 'Hidden from observer'],
      ['id' => 5, 'instance_id' => 'inactive', 'name' => 'Inactive', 'type' => 'pc', 'is_active' => 0],
      ['id' => 6, 'instance_id' => 'outside', 'name' => 'Outside', 'position_q' => 3],
      ['id' => 7, 'instance_id' => 'combat', 'name' => 'Combat', 'location_ref' => 'active', 'position_q' => 0],
      ['id' => 8, 'instance_id' => 'departed', 'name' => 'Departed'],
    ] as $row) {
      $rows[] = $row + $base;
    }
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAll')->with(FetchAs::Associative)->willReturn($rows);
    $database = $this->createMock(Connection::class);
    $database->method('select')->with('dc_campaign_characters', 'cc')->willReturn($this->createSelectMock($statement));
    $database->expects($this->never())->method('insert');
    $database->expects($this->never())->method('update');
    $database->expects($this->never())->method('delete');
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn([
      'phase' => 'encounter', 'encounter_id' => 42,
      'visibility' => ['observer' => ['observer-hidden' => 'undetected']],
    ]);
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('tryGetState')->with(42)->willReturn([
      'campaign_id' => 9, 'status' => 'active', 'room_id' => 'neighbor',
      'participants' => [
        ['entity_id' => 'combat', 'position_q' => 2, 'position_r' => 0],
        ['entity_id' => 'departed', 'position_q' => 3, 'position_r' => 0],
      ],
    ]);
    $projection = $this->getMockBuilder(CanonicalProjectionService::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    $service = new CampaignCharacterRuntimeSyncService($database, $this->createMock(FollowerSubsystemService::class));
    $payload = [
      'active_room_id' => 'active',
      'rooms' => ['neighbor' => ['hexes' => [
        ['q' => 1, 'r' => 0, 'h3_index_res14' => 'cell-1'],
        ['q' => 2, 'r' => 0, 'h3_index_res14' => 'cell-2'],
        ['q' => 3, 'r' => 0, 'h3_index_res14' => 'outside'],
      ]]],
      'entities' => [
        ['entity_type' => 'npc', 'instance_id' => 'stale', 'placement' => ['room_id' => 'neighbor']],
        ['entity_type' => 'npc', 'instance_id' => 'combat', 'placement' => ['room_id' => 'active']],
        ['entity_type' => 'item', 'instance_id' => 'item', 'placement' => ['room_id' => 'neighbor']],
      ],
    ];
    $result = $service->projectScopedNeighborActors($payload, 9, [
      'actor_instance_id' => 'observer',
      'cells_by_room' => ['active' => [], 'neighbor' => ['cell-1' => [], 'cell-2' => []]],
    ], $encounters, $projection, $runtime);

    $this->assertSame(['item', 'ordinary', 'detected', 'combat'], array_column($result['entities'], 'instance_id'));
    $combat = $result['entities'][3];
    $this->assertSame('neighbor', $combat['placement']['room_id']);
    $this->assertSame(2, $combat['placement']['hex']['q']);
    $this->assertTrue($combat['h3_map_only']);
    $this->assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
  }

  public function testNeighborMarkersAreFilteredFromRawAndVisualPayloadsByRoomFog(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, name TEXT, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, position_q INTEGER, position_r INTEGER, state_data TEXT)');
    foreach ([
      ['id' => 1, 'instance_id' => 'visible', 'position_q' => 0, 'campaign_id' => 9],
      ['id' => 2, 'instance_id' => 'fogged', 'position_q' => 1, 'campaign_id' => 9],
      ['id' => 3, 'instance_id' => 'other-campaign', 'position_q' => 0, 'campaign_id' => 10],
    ] as $row) {
      $database->insert('dc_campaign_characters')->fields($row + [
        'name' => 'Actor', 'type' => 'npc', 'is_active' => 1, 'location_type' => 'room',
        'location_ref' => 'b', 'position_r' => 0, 'state_data' => '{}',
      ])->execute();
    }
    $changes_before = $database->query('SELECT total_changes()')->fetchField();
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $c = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        'a' => ['room_id' => 'a', 'metadata' => $marker, 'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => $a],
        ]],
        'b' => ['room_id' => 'b', 'metadata' => $marker, 'gameplay_state' => ['visible_hex_ids' => [$b]], 'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => $b],
          ['q' => 1, 'r' => 0, 'h3_index_res14' => $c],
        ]],
      ],
      'entities' => [],
    ];
    $scope = ['actor_instance_id' => 'observer', 'cells_by_room' => ['a' => [$a => []], 'b' => [$b => [], $c => []]]];
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn(NULL);
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->expects($this->never())->method('tryGetState');
    $projection = $this->getMockBuilder(CanonicalProjectionService::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    $service = new CampaignCharacterRuntimeSyncService($database, $this->createMock(FollowerSubsystemService::class));
    $projected = $service->projectScopedNeighborActors($payload, 9, $scope, $encounters, $projection, $runtime);
    $this->assertSame(['visible', 'fogged'], array_column($projected['entities'], 'instance_id'));
    $visual = (new MapVisualStateProjector())->project($projected, [], [], $scope);
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $raw = (new \ReflectionMethod($controller, 'applyNativeH3CellScope'))->invoke($controller, $projected, $scope);
    $this->assertSame(['visible'], array_column($raw['entities'], 'instance_id'));
    $this->assertSame(['visible'], array_column($visual['occupants']['entities'], 'occupant_id'));
    $this->assertSame([], $visual['actor_roster']['entries']);
    $this->assertSame($changes_before, $database->query('SELECT total_changes()')->fetchField());
  }

  public function testNeighborActorReadIsLimitedToScopedRoomsOutsideCombat(): void {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([]);
    $select = $this->createMock(Select::class);
    $select->method('fields')->willReturnSelf();
    $conditions = [];
    $select->method('condition')->willReturnCallback(
      static function ($field, $value, $operator = NULL) use (&$conditions, $select) {
        $conditions[$field] = [$value, $operator];
        return $select;
      }
    );
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn(NULL);
    $service = new CampaignCharacterRuntimeSyncService($database, $this->createMock(FollowerSubsystemService::class));
    $service->projectScopedNeighborActors([
      'active_room_id' => 'active', 'rooms' => ['neighbor' => ['hexes' => []]], 'entities' => [],
    ], 9, [
      'actor_instance_id' => 'observer', 'cells_by_room' => ['active' => [], 'neighbor' => []],
    ], $this->createMock(EncounterStateService::class), $this->createMock(CanonicalProjectionService::class), $runtime);
    $this->assertSame([['neighbor'], 'IN'], $conditions['location_ref']);
  }

  /**
   * @covers ::syncActiveRoomPlayerEntities
   * @dataProvider campaignPlayerSources
   */
  public function testSyncActiveRoomPlayerEntitiesReplacesTemplatePlayersWithCampaignCharacterRows(int $source_id, int $follower_owner_id, int $hp_current): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $follower_subsystem->expects($this->once())
      ->method('backfillPersistedActorRecordsOnCharacterData')
      ->with($this->isType('array'), (string) $follower_owner_id)
      ->willReturn(['updated' => FALSE]);

    $player_statement = $this->createMock(StatementInterface::class);
    $player_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 218,
        'character_id' => 205,
        'source_character_id' => $source_id,
        'instance_id' => 'pc-63-205',
        'name' => 'Brakouk',
        'hp_current' => $hp_current,
        'hp_max' => 18,
        'armor_class' => 10,
        'character_data' => json_encode([
          'name' => 'Brakouk',
          'skills' => ['medicine' => ['modifier' => 7, 'proficiency' => 'trained']],
          'spells' => ['prepared' => [['id' => 'magic_missile', 'name' => 'Magic Missile']]],
          'feats' => [['id' => 'power_attack', 'name' => 'Power Attack']],
          'inventory' => ['items' => [['item_id' => 'healing-potion', 'item_type' => 'consumable']]],
          'resources' => ['spellSlots' => ['1' => ['current' => 2, 'max' => 2]]],
          'actions' => ['availableActions' => ['feat' => [['id' => 'power_attack', 'name' => 'Power Attack']]]],
        ]),
        'position_q' => -4,
        'position_r' => -3,
        'last_room_id' => 'room-bazaar',
        'location_ref' => 'room-bazaar',
        'updated' => 1778962951,
      ],
    ]);
    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn(FALSE);

    $player_select = $this->createSelectMock($player_statement);
    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);

    $character_select_calls = 0;
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($player_select, $npc_select, $room_select, &$character_select_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        $character_select_calls++;
        return $character_select_calls === 1 ? $player_select : $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $writes = new \ArrayObject();
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class($writes) {
      public function __construct(private \ArrayObject $writes) {}
      public function fields(array $fields): self {
        $this->writes->append($fields);
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });

    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        return [
          'name' => 'Brakouk',
          'campaign_edit' => 'current',
          'skills' => ['medicine' => ['modifier' => 7, 'proficiency' => 'trained']],
          'spells' => ['prepared' => [['id' => 'magic_missile', 'name' => 'Magic Missile']]],
          'feats' => [['id' => 'power_attack', 'name' => 'Power Attack']],
          'inventory' => ['items' => [['item_id' => 'healing-potion', 'item_type' => 'consumable']]],
          'resources' => ['spellSlots' => ['1' => ['current' => 2, 'max' => 2]]],
          'actions' => ['availableActions' => ['feat' => [['id' => 'power_attack', 'name' => 'Power Attack']]]],
        ];
      }
    };

    $payload = [
      'active_room_id' => 'room-bazaar',
      'rooms' => [
        'room-bazaar' => [
          'hexes' => [
            ['q' => -4, 'r' => -3, 'h3_index_res14' => '842a10000000001'],
            ['q' => -3, 'r' => -3, 'h3_index_res14' => '842a10000000002'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'player_character',
          'instance_id' => 'template-player',
          'placement' => [
            'room_id' => 'room-bazaar',
            'hex' => ['q' => 0, 'r' => 0],
          ],
        ],
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc-mira',
          'placement' => [
            'room_id' => 'room-bazaar',
            'hex' => ['q' => -3, 'r' => -3],
          ],
        ],
      ],
    ];

    $result = $service->syncActiveRoomPlayerEntities($payload, 63, 'pc-63-205');

    $this->assertCount(2, $result['entities']);
    $this->assertSame('npc-mira', $result['entities'][0]['instance_id']);
    $this->assertSame('pc-63-205', $result['entities'][1]['instance_id']);
    $this->assertSame('pc-63-205', $result['entities'][1]['entity_instance_id']);
    $this->assertSame('room-bazaar', $result['entities'][1]['placement']['room_id']);
    $this->assertSame(-4, $result['entities'][1]['placement']['hex']['q']);
    $this->assertSame(-3, $result['entities'][1]['placement']['hex']['r']);
    $this->assertSame(218, $result['entities'][1]['state']['metadata']['character_id']);
    $this->assertSame($source_id, $result['entities'][1]['state']['metadata']['source_character_id']);
    $this->assertSame(218, $result['entities'][1]['state']['metadata']['campaign_character_id']);
    $this->assertSame('pc-63-205', $result['entities'][1]['state']['metadata']['runtime_entity_id']);
    $this->assertSame('Brakouk', $result['entities'][1]['state']['metadata']['display_name']);
    $this->assertSame($hp_current, $result['entities'][1]['state']['metadata']['stats']['currentHp']);
    $this->assertSame('current', $result['entities'][1]['state']['character_data']['campaign_edit']);
    $this->assertSame(['medicine' => ['modifier' => 7, 'proficiency' => 'trained']], $result['entities'][1]['state']['skills']);
    $this->assertSame(['prepared' => [['id' => 'magic_missile', 'name' => 'Magic Missile']]], $result['entities'][1]['state']['spells']);
    $this->assertSame([['id' => 'power_attack', 'name' => 'Power Attack']], $result['entities'][1]['state']['feats']);
    $this->assertSame(['items' => [['item_id' => 'healing-potion', 'item_type' => 'consumable']]], $result['entities'][1]['state']['inventory']);
    $this->assertSame(['spellSlots' => ['1' => ['current' => 2, 'max' => 2]]], $result['entities'][1]['state']['resources']);
    $this->assertSame(['availableActions' => ['feat' => [['id' => 'power_attack', 'name' => 'Power Attack']]]], $result['entities'][1]['state']['actions']);
    foreach ($writes as $fields) {
      $this->assertArrayNotHasKey('character_data', $fields);
    }
  }

  public static function campaignPlayerSources(): array {
    return [
      'published source' => [205, 205, 18],
      'campaign-created at zero hp' => [0, 218, 0],
    ];
  }

  public function testFollowerRosterReadsCampaignStateWithoutWritingBackfill(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, type TEXT, character_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 10, 'campaign_id' => 9, 'type' => 'pc', 'character_data' => '{"old":true}', 'updated' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 20, 'campaign_id' => 9, 'source_character_id' => 10, 'type' => 'pc', 'character_data' => '{"wrong":true}', 'updated' => 2,
    ])->execute();
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->expects($this->once())->method('backfillPersistedActorRecordsOnCharacterData')
      ->with(['campaign_edit' => 'current'], '10')
      ->willReturn(['updated' => TRUE, 'character_data' => ['campaign_edit' => 'current', 'follower' => 'prepared']]);
    $followers->expects($this->once())->method('resolveRuntimeFollowerProfiles')
      ->with(['campaign_edit' => 'current', 'follower' => 'prepared'], '10')->willReturn([]);
    $sync = new class($db, $followers) extends CampaignCharacterRuntimeSyncService {
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        if ((int) $record['id'] !== 10) {
          throw new \LogicException('wrong_campaign_owner');
        }
        return ['campaign_edit' => 'current'];
      }
    };
    $this->assertSame([], $sync->getFollowers(9, 10));
    $this->assertSame('{"old":true}', $db->select('dc_campaign_characters', 'c')->fields('c', ['character_data'])->condition('id', 10)->execute()->fetchField());
  }

  public function testFollowerPortraitPreservesCampaignActorReference(): void {
    $sync = new class($this->createMock(Connection::class), $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function needsPortrait(array $record): bool {
        return $this->shouldGenerateRuntimeNpcPortrait(9, $record, '', []);
      }

      protected function resolveCanonicalFollowerOwnerPortrait(int $campaign_id, array $record, array $state = []): string {
        throw new \LogicException('Campaign portrait must not be replaced from the owner.');
      }
    };
    $this->assertFalse($sync->needsPortrait([
      'id' => 11,
      'instance_id' => 'familiar-10',
      'portrait' => '/campaign/familiar.png',
    ]));
    $this->assertFalse($sync->needsPortrait([
      'id' => 11,
      'role' => 'familiar',
      'character_data' => '{"portrait_url":"/campaign/other.png"}',
    ]));
  }

  public function testNpcPortraitPreservesCampaignActorReference(): void {
    $sync = new class($this->createMock(Connection::class), $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function needsPortrait(array $record): bool {
        return $this->shouldGenerateRuntimeNpcPortrait(9, $record, 'canonical-actor', []);
      }

      protected function resolveCanonicalFollowerOwnerPortrait(int $campaign_id, array $record, array $state = []): string {
        throw new \LogicException('Campaign portrait must not be replaced from canon.');
      }
    };
    $this->assertFalse($sync->needsPortrait([
      'id' => 11,
      'instance_id' => 'npc-guide',
      'portrait' => '/campaign/guide.png',
    ]));
  }

  public function testNpcPortraitLinkPreventsCanonicalReplacement(): void {
    $sync = new class($this->createMock(Connection::class), $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function needsPortrait(): bool {
        return $this->shouldGenerateRuntimeNpcPortrait(9, ['id' => 11, 'instance_id' => 'npc-guide'], 'canonical-actor');
      }

      protected function hasPortraitLinkForCampaignCharacter(int $campaign_id, int $record_id): bool {
        return $campaign_id === 9 && $record_id === 11;
      }

      protected function resolveCanonicalLibraryNpcPortrait(array $record, string $content_id, array $state): ?array {
        throw new \LogicException('Campaign portrait link must not be replaced from canon.');
      }
    };
    $this->assertFalse($sync->needsPortrait());
  }

  public function testNpcPortraitDoesNotMatchUnrelatedActorsByName(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_characters} (id INTEGER, type TEXT, instance_id TEXT, state_data TEXT, updated INTEGER)');
    $db->query('CREATE TABLE {dc_generated_image_links} (image_id INTEGER, table_name TEXT, object_id TEXT, slot TEXT, variant TEXT, campaign_id INTEGER, is_primary INTEGER, created INTEGER)');
    $db->query("INSERT INTO {dungeoncrawler_content_characters} VALUES (1, 'npc', 'unrelated', '{\"name\":\"Guide\"}', 1)");
    $db->query("INSERT INTO {dc_generated_image_links} VALUES (2, 'dungeoncrawler_content_characters', '1', 'portrait', 'original', NULL, 1, 1)");
    $sync = new class($db, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function canonicalPortrait(): ?array {
        return $this->resolveCanonicalLibraryNpcPortrait(['instance_id' => 'generated', 'name' => 'Guide'], 'generated', []);
      }

      public function needsPortrait(): bool {
        return $this->shouldGenerateRuntimeNpcPortrait(9, ['id' => 11, 'instance_id' => 'generated', 'name' => 'Guide'], 'generated');
      }

      protected function hasPortraitLinkForCampaignCharacter(int $campaign_id, int $record_id): bool {
        return FALSE;
      }

      protected function hasPortraitCarrierRuntimeNpc(int $campaign_id, string $identity_field, string $identity_value, int $exclude_record_id): bool {
        if ($identity_field === 'name') {
          throw new \LogicException('Unrelated actors may share a name.');
        }
        return FALSE;
      }
    };
    $this->assertNull($sync->canonicalPortrait());
    $this->assertTrue($sync->needsPortrait());
  }

  public function testNpcPortraitRequiresAnExactCanonicalSourceIdentity(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, lifecycle_state TEXT, type TEXT, instance_id TEXT)');
    $db->query('CREATE TABLE {dc_generated_image_links} (image_id INTEGER, table_name TEXT, object_id TEXT, slot TEXT, variant TEXT, campaign_id INTEGER, is_primary INTEGER, created INTEGER)');
    $db->query('CREATE TABLE {dc_generated_images} (id INTEGER, public_url TEXT, file_uri TEXT, status TEXT, deleted INTEGER)');
    foreach ([1 => 'guide', 2 => 'npc_guide'] as $id => $instance) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => 0, 'lifecycle_state' => 'canonical_template', 'type' => 'npc', 'instance_id' => $instance,
      ])->execute();
      $db->insert('dc_generated_image_links')->fields([
        'image_id' => $id, 'table_name' => 'dc_campaign_characters', 'object_id' => (string) $id,
        'slot' => 'portrait', 'variant' => 'original', 'campaign_id' => $id === 1 ? 0 : NULL, 'is_primary' => 1, 'created' => 1,
      ])->execute();
      $db->insert('dc_generated_images')->fields([
        'id' => $id, 'public_url' => '/portrait-' . $id . '.png', 'file_uri' => '', 'status' => 'ready', 'deleted' => 0,
      ])->execute();
    }
    $sync = new class($db, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      public function portrait(array $state): ?array {
        return $this->resolveCanonicalLibraryNpcPortrait(['instance_id' => 'guide'], 'guide', $state);
      }
    };
    $this->assertNull($sync->portrait([]));
    $this->assertSame('/portrait-1.png', $sync->portrait(['source_canonical_actor_id' => 'guide'])['portrait_url']);
    $this->assertSame('/portrait-2.png', $sync->portrait(['source_canonical_actor_id' => 'npc_guide'])['portrait_url']);
    $this->assertNull($sync->portrait(['source_canonical_actor_id' => 'missing']));
  }

  public function testFollowerPortraitReadsCurrentCampaignOwnerState(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, type TEXT, updated INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 10, 'campaign_id' => 9, 'type' => 'pc', 'updated' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 20, 'campaign_id' => 9, 'source_character_id' => 10, 'type' => 'pc', 'updated' => 2,
    ])->execute();
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturn(['updated' => FALSE]);
    $sync = new class($db, $followers) extends CampaignCharacterRuntimeSyncService {
      public function portrait(): string {
        return $this->resolveCanonicalFollowerOwnerPortrait(9, [
          'instance_id' => 'familiar-10', 'source_character_id' => 10,
        ]);
      }
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        if ((int) $record['id'] !== 10) {
          throw new \LogicException('wrong_campaign_owner');
        }
        return ['follower_actor_records' => ['familiar' => [
          'state' => ['metadata' => ['portrait_url' => '/canonical/familiar.png']],
        ]]];
      }
    };
    $this->assertSame('/canonical/familiar.png', $sync->portrait());
  }

  public function testFollowerPortraitUsesExactCampaignOwnerWhenSourceIsShared(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, type TEXT, updated INTEGER)');
    foreach ([10, 20] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => 9, 'source_character_id' => 7, 'type' => 'pc', 'updated' => $id,
      ])->execute();
    }
    $followers = $this->createMock(FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturn(['updated' => FALSE]);
    $sync = new class($db, $followers) extends CampaignCharacterRuntimeSyncService {
      public function portrait(int $owner): string {
        return $this->resolveCanonicalFollowerOwnerPortrait(9, [
          'instance_id' => 'familiar-7', 'source_character_id' => 7,
        ], ['_campaign_owner_actor_id' => $owner]);
      }
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        return ['follower_actor_records' => ['familiar' => [
          'state' => ['metadata' => ['portrait_url' => '/owner-' . $record['id'] . '.png']],
        ]]];
      }
    };
    $this->assertSame('/owner-10.png', $sync->portrait(10));
    $this->assertSame('/owner-20.png', $sync->portrait(20));
    $this->expectExceptionMessage('campaign_follower_owner_missing:30');
    $sync->portrait(30);
  }

  public function testCampaignCreatedPlayerAndFollowerCanTraverse(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, role TEXT, type TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, location_type TEXT, location_ref TEXT, updated INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_actor_runtime_state} (campaign_id INTEGER, actor_instance_id TEXT, room_id TEXT)');
    foreach ([
      ['id' => 10, 'instance_id' => 'hero', 'role' => 'player', 'type' => 'pc', 'source_character_id' => NULL],
      ['id' => 11, 'instance_id' => 'companion', 'role' => 'companion', 'type' => 'npc', 'source_character_id' => NULL, 'state_data' => '{"_campaign_owner_actor_id":10}'],
      ['id' => 12, 'instance_id' => 'bystander', 'role' => 'npc', 'type' => 'npc', 'source_character_id' => 10],
      ['id' => 13, 'instance_id' => 'other-companion', 'role' => 'companion', 'type' => 'npc', 'source_character_id' => 10, 'state_data' => '{"_campaign_owner_actor_id":20}'],
    ] as $row) {
      $db->insert('dc_campaign_characters')->fields($row + ['campaign_id' => 9, 'last_room_id' => 'old'])->execute();
      $db->insert('dc_campaign_actor_runtime_state')->fields([
        'campaign_id' => 9, 'actor_instance_id' => $row['instance_id'], 'room_id' => 'destination',
      ])->execute();
    }
    $sync = new class($db, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      protected function resolvePlacementRoomAndH3(array $payload, string $room, array $placement, string $context): array {
        return ['room_id' => $room, 'h3_index_res14' => 'cell-' . $placement['q']];
      }
      protected function findAdjacentCompanionHex(array $payload, string $room, int $q, int $r, array $occupied, bool $allow_owner_fallback = TRUE): array {
        return ['q' => $q + 1, 'r' => $r];
      }
    };
    $payload = ['entities' => [
      ['instance_id' => 'hero', 'placement' => ['room_id' => 'destination', 'hex' => ['q' => 2, 'r' => 0]]],
      ['instance_id' => 'companion', 'placement' => ['room_id' => 'old', 'hex' => ['q' => 1, 'r' => 0]], 'state' => [
        'metadata' => ['owner_character_id' => 10, 'owner_source_character_id' => 10],
      ]],
    ]];
    $sync->persistTraversingOwnerAndFollowers($payload, 9, 'hero', 'destination');
    $this->assertSame(['q' => 3, 'r' => 0], $payload['entities'][1]['placement']['hex']);
    $this->assertSame('old', $db->select('dc_campaign_characters', 'c')->fields('c', ['last_room_id'])->condition('id', 13)->execute()->fetchField());
    $sync->assertTraversingPlacementsPersisted(9, 'hero', 'destination');
    $db->update('dc_campaign_characters')->fields(['last_room_id' => 'old'])->condition('id', 10)->execute();
    $this->expectExceptionMessage('actor hero did not persist destination');
    $sync->assertTraversingPlacementsPersisted(9, 'hero', 'destination');
  }

  /**
   * @covers ::syncActiveRoomPlayerEntities
   */
  public function testSyncActiveRoomPlayerEntitiesDedupesRuntimeRowsBySourceCharacterIdentity(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);

    $player_statement = $this->createMock(StatementInterface::class);
    $player_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 992,
        'character_id' => 4488,
        'source_character_id' => 4488,
        'instance_id' => 'pc-758-992',
        'name' => 'Burasco',
        'hp_current' => 24,
        'hp_max' => 24,
        'armor_class' => 16,
        'character_data' => json_encode(['name' => 'Burasco']),
        'position_q' => 0,
        'position_r' => 0,
        'position_h3' => '842a10000000010',
        'last_room_id' => 'undead_crypt_entry',
        'location_ref' => 'undead_crypt_entry',
        'updated' => 1778962951,
      ],
      [
        'id' => 811,
        'character_id' => 4488,
        'source_character_id' => 4488,
        'instance_id' => 'pc-758-811',
        'name' => 'Burasco',
        'hp_current' => 24,
        'hp_max' => 24,
        'armor_class' => 16,
        'character_data' => json_encode(['name' => 'Burasco']),
        'position_q' => 1,
        'position_r' => 0,
        'position_h3' => '842a10000000011',
        'last_room_id' => 'undead_crypt_entry',
        'location_ref' => 'undead_crypt_entry',
        'updated' => 1778962900,
      ],
    ]);
    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn(FALSE);

    $player_select = $this->createSelectMock($player_statement);
    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $character_select_calls = 0;
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($player_select, $npc_select, $room_select, &$character_select_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        $character_select_calls++;
        return $character_select_calls === 1 ? $player_select : $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });

    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      protected function loadCampaignPlayerCharacterState(array $record, int $campaign_id): array {
        return ['name' => 'Burasco'];
      }
    };
    $payload = [
      'active_room_id' => 'undead_crypt_entry',
      'rooms' => [
        'undead_crypt_entry' => [
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a10000000010'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => '842a10000000011'],
          ],
        ],
      ],
      'entities' => [],
    ];

    $result = $service->syncActiveRoomPlayerEntities($payload, 758, 'pc-758-992');

    $players = array_values(array_filter($result['entities'], static function (array $entity): bool {
      return ($entity['entity_type'] ?? '') === 'player_character';
    }));
    $this->assertCount(1, $players);
    $this->assertSame('pc-758-992', $players[0]['instance_id']);
    $this->assertSame(992, $players[0]['state']['metadata']['campaign_character_id']);
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesDoesNotMatchByName(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 259,
        'instance_id' => 'npc_scholar_npc',
        'name' => 'Marta the Scholar',
        'state_data' => json_encode([
          'content_id' => 'scholar_npc',
          'role' => 'scholar',
          'team' => 'neutral',
        ]),
        'position_q' => 1,
        'position_r' => 0,
        'location_ref' => 'room-tavern',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('room-tavern');

    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $update = new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    };

    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn($update);

    $payload = [
      'active_room_id' => 'room-tavern',
      'rooms' => [
        'room-tavern' => [
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a10000000003'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => '842a10000000004'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc_wrong_marta',
          'entity_instance_id' => 'npc_wrong_marta',
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => 'wrong_ref',
          ],
          'placement' => [
            'room_id' => 'room-tavern',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'metadata' => [
              'display_name' => 'Marta the Scholar',
              'name' => 'Marta the Scholar',
            ],
          ],
        ],
      ],
    ];

    $result = $service->syncNpcEntities($payload, 69, 'room-tavern');

    $this->assertCount(2, $result['entities']);
    $this->assertSame('npc_wrong_marta', $result['entities'][0]['instance_id']);
    $this->assertSame('npc_scholar_npc', $result['entities'][1]['instance_id']);
    $this->assertSame(259, $result['entities'][1]['state']['metadata']['campaign_character_id']);
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesKeepsMatchedNpcOnItsCurrentHexWhenValid(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 640,
        'instance_id' => 'npc_skeleton_guard_alpha',
        'name' => 'Skeleton Guard Alpha',
        'state_data' => json_encode([
          'content_id' => 'skeleton_guard_alpha',
          'role' => 'guard',
          'team' => 'hostile',
        ]),
        'position_q' => 1,
        'position_r' => 0,
        'location_ref' => 'undead_crypt_entry',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('undead_crypt_entry');
    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });

    $payload = [
      'active_room_id' => 'undead_crypt_entry',
      'rooms' => [
        'undead_crypt_entry' => [
          'hexes' => [
            ['q' => 1, 'r' => 0, 'h3_index_res14' => '842a10000000012'],
            ['q' => 2, 'r' => 0, 'h3_index_res14' => '842a10000000013'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc_skeleton_guard_alpha',
          'entity_instance_id' => 'npc_skeleton_guard_alpha',
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => 'skeleton_guard_alpha',
          ],
          'placement' => [
            'room_id' => 'undead_crypt_entry',
            'hex' => ['q' => 1, 'r' => 0],
          ],
          'state' => [
            'metadata' => [
              'display_name' => 'Skeleton Guard Alpha',
            ],
          ],
        ],
      ],
    ];

    $result = $service->syncNpcEntities($payload, 758, 'undead_crypt_entry');
    $this->assertSame(1, (int) ($result['entities'][0]['placement']['hex']['q'] ?? 0));
    $this->assertSame(0, (int) ($result['entities'][0]['placement']['hex']['r'] ?? 0));
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesReanchorsUndeadCryptSkeletonsToCanonicalPositions(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 641,
        'instance_id' => 'npc_skeleton_guard_alpha',
        'name' => 'Skeleton Guard Alpha',
        'state_data' => json_encode([
          'content_id' => 'skeleton_guard_alpha',
          'role' => 'guard',
          'team' => 'hostile',
        ]),
        'position_q' => 0,
        'position_r' => 0,
        'location_ref' => 'undead_crypt_entry_hall',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('undead_crypt_entry_hall');
    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });

    $payload = [
      'active_room_id' => 'undead_crypt_entry_hall',
      'rooms' => [
        'undead_crypt_entry_hall' => [
          'room_id' => 'undead_crypt_entry_hall',
          'source_room_id' => 'tpl_room_crypt_anteroom',
          'room_type' => 'starter_undead_crypt',
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a10000000020'],
            ['q' => 3, 'r' => 2, 'h3_index_res14' => '842a10000000021'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc_skeleton_guard_alpha',
          'entity_instance_id' => 'npc_skeleton_guard_alpha',
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => 'skeleton_guard_alpha',
          ],
          'placement' => [
            'room_id' => 'undead_crypt_entry_hall',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'metadata' => [
              'display_name' => 'Skeleton Guard Alpha',
            ],
          ],
        ],
      ],
    ];

    $result = $service->syncNpcEntities($payload, 758, 'undead_crypt_entry_hall');
    $this->assertSame(3, (int) ($result['entities'][0]['placement']['hex']['q'] ?? 0));
    $this->assertSame(2, (int) ($result['entities'][0]['placement']['hex']['r'] ?? 0));
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesEnrichesExistingEntityInPlace(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 259,
        'instance_id' => 'npc_scholar_npc',
        'name' => 'Marta the Scholar',
        'state_data' => json_encode([
          'content_id' => 'scholar_npc',
          'role' => 'quest_giver',
          'description' => 'Scholar on alert',
          'team' => 'neutral',
        ]),
        'position_q' => 1,
        'position_r' => 0,
        'location_ref' => 'room-tavern',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('room-tavern');

    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $empty_statement = $this->createMock(StatementInterface::class);
    $empty_statement->method('fetchField')->willReturn(FALSE);
    $link_statement = $this->createMock(StatementInterface::class);
    $link_statement->method('fetchField')->willReturn(FALSE);
    $library_select = $this->createSelectMock($empty_statement);
    $campaign_portrait_select = $this->createSelectMock($link_statement);
    $existing_library_link_select = $this->createSelectMock($empty_statement);
    $select_calls = ['dc_generated_image_links' => 0];
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select, $library_select, $campaign_portrait_select, $existing_library_link_select, &$select_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_characters' && $alias === 'lib') {
        return $library_select;
      }
      if ($table === 'dungeoncrawler_content_characters' && $alias === 'c') {
        return $library_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      if ($table === 'dc_generated_image_links' && $alias === 'l') {
        $select_calls['dc_generated_image_links']++;
        return $select_calls['dc_generated_image_links'] === 1 ? $campaign_portrait_select : $existing_library_link_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });
    $database->method('insert')->willReturnCallback(function (string $table) {
      return new class($table) {
        public function __construct(private readonly string $table) {}
        public function fields(array $fields): self {
          return $this;
        }
        public function execute(): int {
          return $this->table === 'dc_campaign_characters' ? 777 : 1;
        }
      };
    });

    $payload = [
      'active_room_id' => 'room-tavern',
      'rooms' => [
        'room-tavern' => [
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a10000000005'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => '842a10000000006'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc_scholar_npc',
          'entity_instance_id' => 'npc_scholar_npc',
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => 'scholar_npc',
          ],
          'placement' => [
            'room_id' => 'room-tavern',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'metadata' => [
              'display_name' => 'Marta the Scholar',
              'name' => 'Marta the Scholar',
            ],
          ],
        ],
      ],
    ];

    $result = $service->syncNpcEntities($payload, 69, 'room-tavern');

    $this->assertCount(1, $result['entities']);
    $this->assertSame('npc_scholar_npc', $result['entities'][0]['instance_id']);
    $this->assertSame('npc_scholar_npc', $result['entities'][0]['entity_instance_id']);
    $this->assertSame(259, $result['entities'][0]['state']['metadata']['character_id']);
    $this->assertSame(259, $result['entities'][0]['state']['metadata']['campaign_character_id']);
    $this->assertSame('npc_scholar_npc', $result['entities'][0]['state']['metadata']['runtime_entity_id']);
    $this->assertSame('quest_giver', $result['entities'][0]['state']['metadata']['role']);
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesPreservesExactPrefixedContentId(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new class($database, $follower_subsystem) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 398,
        'instance_id' => 'npc_tavern_keeper',
        'name' => 'Eldric',
        'state_data' => json_encode([
          'content_id' => 'npc_tavern_keeper',
          'role' => 'contact',
          'team' => 'neutral',
        ]),
        'position_q' => 2,
        'position_r' => 1,
        'location_ref' => 'room-tavern',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('room-tavern');

    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });

    $update = new class() {
      public array $fields = [];
      public function fields(array $fields): self {
        $this->fields = array_replace($this->fields, $fields);
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    };
    $database->method('update')->with('dc_campaign_characters')->willReturn($update);

    $payload = [
      'active_room_id' => 'room-tavern',
      'rooms' => [
        'room-tavern' => [
          'hexes' => [
            ['q' => 2, 'r' => 1, 'h3_index_res14' => '842a10000000007'],
            ['q' => 1, 'r' => 1, 'h3_index_res14' => '842a10000000008'],
          ],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'npc_tavern_keeper',
          'entity_instance_id' => 'npc_tavern_keeper',
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => 'tavern_keeper',
          ],
          'placement' => [
            'room_id' => 'room-tavern',
            'hex' => ['q' => 2, 'r' => 1],
          ],
          'state' => [
            'metadata' => [
              'display_name' => 'Eldric',
              'name' => 'Eldric',
            ],
          ],
        ],
      ],
    ];

    $result = $service->syncNpcEntities($payload, 295, 'room-tavern');

    $this->assertCount(1, $result['entities']);
    $this->assertSame('npc_tavern_keeper', $result['entities'][0]['instance_id']);
    $this->assertSame('npc_tavern_keeper', $result['entities'][0]['entity_ref']['content_id']);
    $this->assertSame(398, $result['entities'][0]['state']['metadata']['campaign_character_id']);
    $this->assertArrayHasKey('state_data', $update->fields);
    $state_data = json_decode((string) $update->fields['state_data'], TRUE);
    $this->assertSame('npc_tavern_keeper', $state_data['content_id'] ?? NULL);
  }

  /**
   * @covers ::syncActiveRoomPlayerEntities
   */
  public function testSyncActiveRoomPlayerEntitiesStillSyncsNpcsWithoutActivePlayers(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $service = new CampaignCharacterRuntimeSyncService($database, $follower_subsystem);

    $player_statement = $this->createMock(StatementInterface::class);
    $player_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([]);
    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 259,
        'instance_id' => 'npc_scholar_npc',
        'name' => 'Marta the Scholar',
        'state_data' => json_encode([
          'content_id' => 'scholar_npc',
          'role' => 'quest_giver',
          'description' => 'Scholar on alert',
          'team' => 'neutral',
        ]),
        'position_q' => 1,
        'position_r' => 0,
        'location_ref' => 'tavern_entrance',
      ],
    ]);
    $room_id_statement = $this->createMock(StatementInterface::class);
    $room_id_statement->method('fetchField')->willReturn(FALSE);
    $room_name_statement = $this->createMock(StatementInterface::class);
    $room_name_statement->method('fetchCol')->willReturn(['tavern_entrance']);

    $player_select = $this->createSelectMock($player_statement);
    $npc_select = $this->createSelectMock($npc_statement);
    $room_id_select = $this->createSelectMock($room_id_statement);
    $room_name_select = $this->createSelectMock($room_name_statement);

    $character_select_calls = 0;
    $room_select_calls = 0;
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($player_select, $npc_select, $room_id_select, $room_name_select, &$character_select_calls, &$room_select_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        $character_select_calls++;
        return $character_select_calls === 1 ? $player_select : $npc_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        $room_select_calls++;
        return $room_select_calls === 1 ? $room_id_select : $room_name_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });

    $payload = [
      'active_room_id' => '7f2f1051-5f88-45a2-a66a-0f7063900001',
      'rooms' => [
        [
          'room_id' => '7f2f1051-5f88-45a2-a66a-0f7063900001',
          'name' => 'The Gilded Tankard',
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a10000000009'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => '842a1000000000a'],
          ],
        ],
      ],
      'entities' => [],
    ];

    $result = $service->syncActiveRoomPlayerEntities($payload, 69, 'pc-69-198');

    $this->assertCount(1, $result['entities']);
    $this->assertSame('npc_scholar_npc', $result['entities'][0]['instance_id']);
    $this->assertSame('scholar_npc', $result['entities'][0]['entity_ref']['content_id']);
    $this->assertSame(259, $result['entities'][0]['state']['metadata']['character_id']);
    $this->assertSame(259, $result['entities'][0]['state']['metadata']['campaign_character_id']);
    $this->assertSame('npc_scholar_npc', $result['entities'][0]['state']['metadata']['runtime_entity_id']);
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomNpcEntitiesSeedsRuntimeSheetAndPortraitGeneration(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $npc_sheet_generation = $this->createMock(NpcSheetGenerationService::class);
    $portrait_generator = $this->createMock(CharacterPortraitGenerationService::class);
    $service = new class($database, $follower_subsystem, $npc_sheet_generation, $portrait_generator) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 329,
        'instance_id' => 'npc_bousterous',
        'name' => 'Bousterous',
        'state_data' => json_encode([
          'content_id' => 'bousterous',
          'role' => 'merchant',
          'description' => 'Inventor merchant',
          'team' => 'neutral',
          'metadata' => [
            'display_name' => 'Bousterous',
            'occupation' => 'Inventor merchant',
          ],
        ]),
        'character_data' => json_encode([
          'name' => 'Bousterous',
          'basicInfo' => [
            'ancestry' => 'elf',
            'class' => 'inventor',
          ],
          'profile' => [
            'appearance' => 'Sharp-featured elf merchant',
          ],
        ]),
        'uid' => 0,
        'position_q' => 0,
        'position_r' => 0,
        'location_ref' => 'market_building',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('market_building');

    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $empty_statement = $this->createMock(StatementInterface::class);
    $empty_statement->method('fetchField')->willReturn(FALSE);
    $link_statement = $this->createMock(StatementInterface::class);
    $link_statement->method('fetchField')->willReturn(FALSE);
    $library_select = $this->createSelectMock($empty_statement);
    $campaign_portrait_select = $this->createSelectMock($link_statement);
    $existing_library_link_select = $this->createSelectMock($empty_statement);
    $generated_image_link_calls = 0;
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select, $library_select, $campaign_portrait_select, $existing_library_link_select, &$generated_image_link_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_characters' && $alias === 'lib') {
        return $library_select;
      }
      if ($table === 'dungeoncrawler_content_characters' && $alias === 'c') {
        return $library_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      if ($table === 'dc_generated_image_links' && $alias === 'l') {
        $generated_image_link_calls++;
        return $generated_image_link_calls === 1 ? $campaign_portrait_select : $existing_library_link_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });
    $database->method('insert')->willReturnCallback(function (string $table) {
      return new class($table) {
        public function __construct(private readonly string $table) {}
        public function fields(array $fields): self {
          return $this;
        }
        public function execute(): int {
          return $this->table === 'dc_campaign_characters' ? 777 : 1;
        }
      };
    });

    $npc_sheet_generation->expects($this->once())
      ->method('enqueueNpcSheetGeneration')
      ->with(85, 'npc_bousterous', $this->callback(static function (array $seed): bool {
        return ($seed['name'] ?? '') === 'Bousterous'
          && ($seed['role'] ?? '') === 'merchant'
          && ($seed['instance_id'] ?? '') === 'npc_bousterous';
      }));

    $portrait_generator->expects($this->once())
      ->method('generatePortrait')
      ->with(
        $this->callback(static function (array $payload): bool {
          return ($payload['name'] ?? '') === 'Bousterous'
            && !empty($payload['portrait_generate']);
        }),
        329,
        0,
        85,
        ['generate' => TRUE]
      );

    $payload = [
      'active_room_id' => 'market_building',
      'rooms' => [
        'market_building' => [
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a1000000000b'],
          ],
        ],
      ],
      'entities' => [],
    ];

    $result = $service->syncNpcEntities($payload, 85, 'market_building');

    $this->assertCount(1, $result['entities']);
    $this->assertSame(329, $result['entities'][0]['state']['metadata']['character_id']);
    $this->assertSame('bousterous', $result['entities'][0]['entity_ref']['content_id']);
  }

  /**
   * @covers ::syncActiveRoomNpcEntities
   */
  public function testSyncActiveRoomFamiliarDoesNotCreateAnotherActorOrGenerateNpcSheet(): void {
    $database = $this->createMock(Connection::class);
    $follower_subsystem = $this->createMock(FollowerSubsystemService::class);
    $follower_subsystem->method('resolveRuntimeFollowerProfiles')->willReturn([]);
    $npc_sheet_generation = $this->createMock(NpcSheetGenerationService::class);
    $portrait_generator = $this->createMock(CharacterPortraitGenerationService::class);
    $service = new class($database, $follower_subsystem, $npc_sheet_generation, $portrait_generator) extends CampaignCharacterRuntimeSyncService {
      public function syncNpcEntities(array $payload, int $campaign_id, string $active_room_id): array {
        return $this->syncActiveRoomNpcEntities($payload, $campaign_id, $active_room_id);
      }
    };

    $npc_statement = $this->createMock(StatementInterface::class);
    $npc_statement->method('fetchAll')->with(FetchAs::Associative)->willReturn([
      [
        'id' => 931,
        'instance_id' => 'npc_familiar_weasel',
        'name' => 'Mimi',
        'state_data' => json_encode([
          'content_id' => 'familiar_weasel',
          'role' => 'familiar',
          'description' => '',
          'team' => 'ally',
          'metadata' => [
            'follower_kind' => 'familiar',
            'familiar_type' => 'weasel',
          ],
        ]),
        'character_data' => json_encode([
          'name' => 'Mimi',
          'type' => 'npc',
          'role' => 'familiar',
          'stats' => [
            'maxHp' => 5,
            'currentHp' => 5,
            'speed' => 25,
          ],
        ]),
        'uid' => 0,
        'position_q' => 0,
        'position_r' => 0,
        'location_ref' => 'room-entry',
      ],
    ]);
    $room_statement = $this->createMock(StatementInterface::class);
    $room_statement->method('fetchField')->willReturn('room-entry');

    $npc_select = $this->createSelectMock($npc_statement);
    $room_select = $this->createSelectMock($room_statement);
    $empty_statement = $this->createMock(StatementInterface::class);
    $empty_statement->method('fetchField')->willReturn(FALSE);
    $link_statement = $this->createMock(StatementInterface::class);
    $link_statement->method('fetchField')->willReturn(FALSE);
    $library_select = $this->createSelectMock($empty_statement);
    $campaign_portrait_select = $this->createSelectMock($link_statement);
    $existing_library_link_select = $this->createSelectMock($empty_statement);
    $generated_image_link_calls = 0;
    $database->method('select')->willReturnCallback(function (string $table, string $alias) use ($npc_select, $room_select, $library_select, $campaign_portrait_select, $existing_library_link_select, &$generated_image_link_calls) {
      if ($table === 'dc_campaign_characters' && $alias === 'cc') {
        return $npc_select;
      }
      if ($table === 'dc_campaign_characters' && $alias === 'lib') {
        return $library_select;
      }
      if ($table === 'dungeoncrawler_content_characters' && $alias === 'c') {
        return $library_select;
      }
      if ($table === 'dc_campaign_districts' && $alias === 'r') {
        return $room_select;
      }
      if ($table === 'dc_generated_image_links' && $alias === 'l') {
        $generated_image_link_calls++;
        return $generated_image_link_calls === 1 ? $campaign_portrait_select : $existing_library_link_select;
      }
      throw new \RuntimeException(sprintf('Unexpected select %s %s', $table, $alias));
    });
    $database->method('update')->with('dc_campaign_characters')->willReturn(new class() {
      public function fields(array $fields): self {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function execute(): int {
        return 1;
      }
    });
    $database->expects($this->never())->method('insert');
    $npc_sheet_generation->expects($this->never())->method('enqueueNpcSheetGeneration');
    $portrait_generator->expects($this->never())->method('generatePortrait');

    $payload = [
      'active_room_id' => 'room-entry',
      'rooms' => [
        'room-entry' => [
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => '842a1000000000c'],
          ],
        ],
      ],
      'entities' => [],
    ];

    $result = $service->syncNpcEntities($payload, 294, 'room-entry');
    $this->assertCount(1, $result['entities']);
    $this->assertSame('npc_familiar_weasel', $result['entities'][0]['instance_id']);
  }

  /**
   * Build a generic fluent select mock.
   */
  protected function createSelectMock(StatementInterface $statement): Select {
    $select = $this->createMock(Select::class);
    $or_condition = new class() {
      public function condition(string $field, mixed $value, ?string $operator = NULL): self {
        return $this;
      }
      public function isNull(string $field): self {
        return $this;
      }
    };
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('orConditionGroup')->willReturn($or_condition);
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    return $select;
  }

}
