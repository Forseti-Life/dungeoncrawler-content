<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Controller\CampaignController;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignLifecycleService;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterCreationService;
use Drupal\dungeoncrawler_content\Service\CharacterQuickPlayBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\GameCoordinatorService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\RuntimeBootstrapService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests campaign launch context behavior for character-specific resume.
 *
 * @group dungeoncrawler_content
 * @group controller
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Controller\CampaignController
 */
class CampaignControllerLaunchContextTest extends UnitTestCase {

  /**
   * Bulk deletion preflights every campaign before preserving any character.
   */
  public function testBulkDeletionPreflightsAllCampaigns(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER, uid INTEGER, name TEXT, status TEXT, changed INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, uuid TEXT, uid INTEGER, campaign_id INTEGER, character_id INTEGER, instance_id TEXT, role TEXT, type TEXT, status INTEGER, state_data TEXT)');
    $db->insert('dc_campaigns')->fields([
      'id' => 1,
      'uid' => 1,
      'name' => 'First',
      'status' => 'archived',
      'changed' => 2,
    ])->execute();
    $db->insert('dc_campaigns')->fields([
      'id' => 2,
      'uid' => 1,
      'name' => 'Second',
      'status' => 'archived',
      'changed' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17,
      'campaign_id' => 2,
      'state_data' => '{"storyline_actor_source_hash":"uncomposed"}',
    ])->execute();
    $user = $this->createMock(AccountInterface::class);
    $user->method('id')->willReturn(1);
    $controller = new class($db, $user) extends CampaignController {

      /**
       * Creates a controller with the dependencies used by this test.
       */
      public function __construct(Connection $database, private AccountInterface $account) {
        $this->database = $database;
        $this->time = new class implements \Drupal\Component\Datetime\TimeInterface {
          public function getCurrentTime(): int { return 100; }
          public function getRequestTime(): int { return 100; }
          public function getRequestMicroTime(): int|float { return 100; }
          public function getCurrentMicroTime(): int|float { return 100; }
        };
      }

      /**
       * {@inheritdoc}
       */
      protected function currentUser() {
        return $this->account;
      }

    };
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $stack = new RequestStack();
    $stack->push(Request::create('/'));
    $container->set('request_stack', $stack);
    $generator = $this->createMock(UrlGeneratorInterface::class);
    $generator->method('generateFromRoute')->willReturn('/archived');
    $container->set('url_generator', $generator);
    $container->set('cache_tags.invalidator', $this->createMock(\Drupal\Core\Cache\CacheTagsInvalidatorInterface::class));
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(\Drupal\Core\Logger\LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    $container->set('messenger', $this->createMock(\Drupal\Core\Messenger\MessengerInterface::class));
    \Drupal::setContainer($container);
    try {
      try {
        $controller->deleteAllArchivedCampaigns();
        $this->fail('A marked actor in the second campaign must stop the bulk deletion.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('storyline_actor_inventory_composition_unavailable:17', $exception->getMessage());
      }
      $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaigns}')->fetchField());
      $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters}')->fetchField());
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  /**
   * Visited locations reject uncomposed active quests and actors.
   */
  public function testVisitedLocationsRequireComposedSources(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER, uid INTEGER, theme TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (id INTEGER, campaign_id INTEGER, quest_id TEXT, status TEXT, location_id TEXT, generated_objectives TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, name TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, name TEXT, description TEXT)');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, fog_state TEXT, last_visited INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, location_type TEXT, location_ref TEXT, state_data TEXT)');
    $db->insert('dc_campaigns')->fields(['id' => 1, 'uid' => 1, 'theme' => 'classic'])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17,
      'campaign_id' => 1,
      'state_data' => '{"storyline_actor_source_hash":"uncomposed"}',
    ])->execute();
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'name' => 'Dungeon',
      'dungeon_data' => '{"rooms":[]}',
      'updated' => 1,
    ])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'quest_id' => 'legacy',
      'status' => 'active',
      'generated_objectives' => '[]',
      'quest_data' => '{}',
    ])->execute();
    $hash_fields = [
      'source_hash',
      'instance_token',
      'instance_source_hash',
      'institution_sources_hash',
      'objective_type_source_hash',
      'label_source_hash',
      'goal_source_hash',
    ];
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2,
      'campaign_id' => 1,
      'quest_id' => 'bound',
      'status' => 'active',
      'generated_objectives' => '[]',
      'quest_data' => json_encode(['storyline_quest_source_binding' => array_fill_keys($hash_fields, str_repeat('a', 64))], JSON_THROW_ON_ERROR),
    ])->execute();
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $user = $this->createMock(AccountInterface::class);
    $user->method('id')->willReturn(1);
    $controller = new class($db, $membership, $user) extends CampaignController {

      /**
       * Creates a controller with the dependencies used by this test.
       */
      public function __construct(Connection $database, CampaignMembershipService $membership, private AccountInterface $account) {
        $this->database = $database;
        $this->campaignMembership = $membership;
      }

      /**
       * {@inheritdoc}
       */
      protected function currentUser() {
        return $this->account;
      }

      /**
       * Exercises the single-campaign deletion entry point.
       */
      public function deleteForTest(int $campaign_id): int {
        return $this->permanentlyDeleteCampaignById($campaign_id, 'Campaign', 1);
      }

    };
    try {
      $controller->listVisitedLocations(1);
      $this->fail('An uncomposed actor must block visited-location reads.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:17', $exception->getMessage());
    }
    try {
      $controller->deleteForTest(1);
      $this->fail('Deletion must not detach an uncomposed actor.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:17', $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->execute();
    try {
      $controller->listVisitedLocations(1);
      $this->fail('An uncomposed active quest must block visited-location reads.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('storyline_quest_binding_storage_unavailable', $exception->getMessage());
    }
    try {
      $controller->deleteForTest(1);
      $this->fail('Deletion must not orphan an uncomposed quest.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('storyline_quest_binding_storage_unavailable', $exception->getMessage());
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{'])->condition('id', 2)->execute();
    try {
      $controller->listVisitedLocations(1);
      $this->fail('Invalid active quest data must not bypass source validation.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('storyline_quest_binding_marker_data_invalid', $exception->getMessage());
    }
    $db->update('dc_campaign_quests')->fields(['status' => 'completed'])->condition('id', 2)->execute();
    $response = json_decode($controller->listVisitedLocations(1)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($response['success']);
    $this->assertSame(1, $response['campaign_id']);
  }

  /**
   * Tests resume launch queries omit forced room and hex coordinates.
   *
   * @covers ::buildHexmapLaunchQuery
   */
  public function testBuildHexmapLaunchQueryForResumeOmitsForcedRoomAndHex(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod(CampaignController::class, 'buildHexmapLaunchQuery');
    $method->setAccessible(TRUE);

    $decoded = [
      'level_id' => 'level-42',
      'hex_map' => [
        'map_id' => 'map-42',
      ],
      'rooms' => [
        ['room_id' => 'room-entry'],
        ['room_id' => 'room-next'],
      ],
    ];

    $query = $method->invoke($controller, 9, 77, $decoded, 'map-42', TRUE);

    $this->assertSame(9, $query['campaign_id']);
    $this->assertSame(77, $query['character_id']);
    $this->assertSame('level-42', $query['dungeon_level_id']);
    $this->assertSame('map-42', $query['map_id']);
    $this->assertArrayNotHasKey('room_id', $query);
    $this->assertArrayNotHasKey('next_room_id', $query);
    $this->assertArrayNotHasKey('start_q', $query);
    $this->assertArrayNotHasKey('start_r', $query);
  }

  /**
   * Tests non-resume launch queries still seed explicit entry-room defaults.
   *
   * @covers ::buildHexmapLaunchQuery
   */
  public function testBuildHexmapLaunchQueryForExplicitEntryIncludesRoomAndHex(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod(CampaignController::class, 'buildHexmapLaunchQuery');
    $method->setAccessible(TRUE);

    $decoded = [
      'level_id' => 'level-7',
      'hex_map' => [
        'map_id' => 'map-7',
      ],
      'rooms' => [
        ['room_id' => 'room-entry'],
        ['room_id' => 'room-next'],
      ],
    ];

    $query = $method->invoke($controller, 5, 12, $decoded, 'map-7', FALSE);

    $this->assertSame('room-entry', $query['room_id']);
    $this->assertSame('room-next', $query['next_room_id']);
    $this->assertSame(0, $query['start_q']);
    $this->assertSame(0, $query['start_r']);
  }

  /**
   * Tests persisted location fields are preserved for attached characters.
   *
   * @covers ::resolveCharacterLocationFields
   */
  public function testResolveCharacterLocationFieldsPreservesExistingState(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod(CampaignController::class, 'buildDetachedPlayerCharacterFieldsForDeletion');
    $method->setAccessible(TRUE);

    $location = $method->invoke($controller, (object) ['uuid' => 'actor-h3', 'id' => 17], 1234567890);

    $this->assertSame('', $location['position_h3']);
    $this->assertSame('', $location['position_world_id']);
    $this->assertSame(0, $location['position_level_id']);
  }

  /**
   * Tests missing location state falls back to global defaults.
   *
   * @covers ::resolveCharacterLocationFields
   */
  public function testResolveCharacterLocationFieldsDefaultsWhenMissing(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod(CampaignController::class, 'buildDetachedPlayerCharacterFieldsForDeletion');
    $method->setAccessible(TRUE);

    $location = $method->invoke($controller, (object) ['id' => 17], 1234567890);

    $this->assertSame('', $location['position_h3']);
    $this->assertSame('', $location['position_world_id']);
    $this->assertSame(0, $location['position_level_id']);
  }

  /**
   * Builds a controller with mocked dependencies.
   */
  private function buildController(): CampaignController {
    $database = $this->createMock(Connection::class);
    $current_user = $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class);
    $repository = $this->createMock(CharacterRepository::class);
    return new CampaignController(
      $database,
      new CharacterCreationService(
        $database,
        $current_user,
        new CharacterBuilder(),
        new CharacterQuickPlayBuilder(),
        $repository,
        $this->createMock(ActorCommandProcessor::class),
      ),
      $repository,
      $this->createMock(FormBuilderInterface::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(InstitutionMembershipService::class),
      $this->createMock(CampaignCharacterRuntimeResolverService::class),
      $this->createMock(GameCoordinatorService::class),
      $this->createMock(NavigationService::class),
      $this->createMock(RuntimeBootstrapService::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(CampaignLifecycleService::class),
      $this->createMock(CampaignMembershipService::class),
    );
  }

}
