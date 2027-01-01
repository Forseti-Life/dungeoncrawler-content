<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\CampaignClockService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\CampaignNameGeneratorService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\ActorCandidateResolver;
use Drupal\dungeoncrawler_content\Service\Generation\ActorInstantiationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationQueueDispatcher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictQueueLauncher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictQueueSubmission;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveCanonicalPublisher;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisioner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPopulationInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPopulationService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class ForestCaveDistrictProvisionerTest extends UnitTestCase {

  private string|false $previousDistrictDrain = FALSE;

  /**
   * @var array<int,array<string,mixed>>
   */
  private array $submittedDistrictItems = [];

  public function testCanonicalPublisherAcceptsInitialRevisionZeroDrafts(): void {
    $publisher = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/Generation/ForestCaveCanonicalPublisher.php');
    self::assertIsString($publisher);
    self::assertStringContainsString("\$room_draft_id === '' || \$room_revision < 0", $publisher);
    self::assertStringContainsString("\$dungeon_draft_id === '' || \$dungeon_revision < 0", $publisher);
  }

  public function testSharedTransitionProfilesUseWholeFootSlope(): void {
    $upper = DistrictTransitionRules::elevationProfileForLength(TRUE, 20);
    $lower = DistrictTransitionRules::elevationProfileForLength(FALSE, 20);
    self::assertSame(0, $upper[0]);
    self::assertSame(-1, $upper[1]);
    self::assertSame(-20, $upper[19]);
    self::assertSame(20, $lower[0]);
    self::assertSame(19, $lower[1]);
    self::assertSame(0, $lower[19]);
    foreach ($upper as $index => $elevation) {
      self::assertSame($elevation + 20, $lower[$index]);
      if ($index > 0) {
        self::assertLessThanOrEqual(2, abs($elevation - $upper[$index - 1]));
      }
    }
  }

  public function testSubterraneanLightingIsDimOnlyNearOpenings(): void {
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $nearby = H3SpatialHelper::h3GridDisk($entry, 1);
    $near = $nearby[1];
    $far = H3SpatialHelper::h3GridDisk($entry, 2)[18];
    $dim = ForestCaveDistrictProvisioner::openingLightingCells([$entry]);

    self::assertSame('bright_light', ForestCaveDistrictProvisioner::lightingForGeneratedCell(0, $entry, $dim));
    self::assertSame('dim_light', ForestCaveDistrictProvisioner::lightingForGeneratedCell(-1, $entry, $dim));
    self::assertSame('dim_light', ForestCaveDistrictProvisioner::lightingForGeneratedCell(-1, $near, $dim));
    self::assertSame('darkness', ForestCaveDistrictProvisioner::lightingForGeneratedCell(-1, $far, $dim));
  }

  public function testVerticalElevationUsesAdjacentCeilingAndExemptsSharedTransition(): void {
    $db = $this->database();
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $hexes = array_map(static fn(string $h3): array => [
      'h3_index_res14' => $h3,
      'elevation_ft' => 0,
      'terrain_type' => 'dirt',
      'passable' => TRUE,
    ], H3SpatialHelper::districtTacticalCells($entry));
    $package = [
      'source_dungeon_id' => 'upper',
      'source_version_id' => 'upper-v1',
      'published' => [
        'source' => ['dungeon_id' => 'upper', 'version_id' => 'upper-v1'],
        'aggregate' => ['metadata' => [
          'ceiling_height_ft' => 1000,
          'compiled_surface' => ['surface_id' => 'upper', 'hexes' => $hexes],
        ]],
      ],
    ];
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'upper',
      'published_version_id' => 'upper-v1',
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => $district,
      'h3_resolution' => 10,
    ])->execute();
    $db->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'upper-v1',
      'dungeon_id' => 'upper',
      'package_payload' => json_encode($package, JSON_THROW_ON_ERROR),
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => $district,
      'h3_resolution' => 10,
    ])->execute();
    $method = new \ReflectionMethod(ForestCaveDistrictProvisioner::class, 'planVerticalElevationSeparation');
    $provisioner = new ForestCaveDistrictProvisioner($db, $this->copies($db));
    $candidate = ['hexes' => [[
      'h3_index_res14' => $entry,
      'q' => 0,
      'r' => 0,
      'elevation_ft' => 20,
    ]]];
    $request = [
      'campaign_id' => 1,
      'world_id' => 'world',
      'level_id' => -1,
      'district_h3' => $district,
    ];
    $plan = $method->invoke($provisioner, [
      'metadata' => [
        'ceiling_height_ft' => 15,
        'vertical_transitions' => [],
      ],
    ], $candidate, $request);
    self::assertSame(10, $plan['changes'][$entry]['to_ft']);
    self::assertSame(15, $plan['candidate_ceiling_height_ft']);
    $shared = $method->invoke($provisioner, [
      'metadata' => [
        'ceiling_height_ft' => 15,
        'vertical_transitions' => [['path_h3' => [$entry]]],
      ],
    ], $candidate, $request);
    self::assertSame([], $shared['changes']);
    self::assertSame(1, $shared['transition_exemptions']);
  }

  protected function setUp(): void {
    parent::setUp();
    $this->previousDistrictDrain = getenv('DUNGEONCRAWLER_DISTRICT_DRAIN');
    $this->submittedDistrictItems = [];
    putenv('DUNGEONCRAWLER_DISTRICT_DRAIN=1');
  }

  protected function tearDown(): void {
    if ($this->previousDistrictDrain === FALSE) {
      putenv('DUNGEONCRAWLER_DISTRICT_DRAIN');
    }
    else {
      putenv('DUNGEONCRAWLER_DISTRICT_DRAIN=' . $this->previousDistrictDrain);
    }
    parent::tearDown();
  }

  public function testCanonicalCandidateUsesPublishedNeighborsWithoutCampaignWrites(): void {
    $db = $this->database();
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    while (ForestCaveDistrictPlanner::proposesDownward('1', 'world', $district, 0)
      || ForestCaveDistrictPlanner::proposesDownward('1', 'world', $district, 1)) {
      $district = H3SpatialHelper::h3GridDisk($district, 1)[1];
    }
    $neighbor = H3SpatialHelper::h3GridDisk($district, 1)[1];
    $neighbor_center = H3SpatialHelper::h3CellCenter($neighbor);
    $neighbor_entry = H3SpatialHelper::latLngToH3Index($neighbor_center['latitude'], $neighbor_center['longitude'], 14);
    $neighbor_hexes = array_map(static fn(string $h3): array => [
      'h3_index_res14' => $h3, 'elevation_ft' => 0, 'terrain_type' => 'dirt', 'passable' => TRUE,
    ], H3SpatialHelper::districtTacticalCells($neighbor_entry));
    $package = [
      'source_dungeon_id' => 'neighbor',
      'source_version_id' => 'neighbor-v1',
      'published' => [
        'source' => ['dungeon_id' => 'neighbor', 'version_id' => 'neighbor-v1'],
        'aggregate' => ['metadata' => ['compiled_surface' => ['surface_id' => 'neighbor', 'hexes' => $neighbor_hexes]]],
      ],
    ];
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'neighbor', 'published_version_id' => 'neighbor-v1',
      'world_id' => 'world', 'level_id' => 0, 'district_h3' => $neighbor, 'h3_resolution' => 10,
    ])->execute();
    $db->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'neighbor-v1', 'dungeon_id' => 'neighbor',
      'package_payload' => json_encode($package, JSON_THROW_ON_ERROR),
      'world_id' => 'world', 'level_id' => 0, 'district_h3' => $neighbor, 'h3_resolution' => 10,
    ])->execute();
    $request = [
      'campaign_id' => 1,
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => $district,
      'seed' => 'seed',
      'party_level' => 1,
      'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
      'vertical_rule' => ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
    ];
    $provisioner = new ForestCaveDistrictProvisioner($db, $this->copies($db));
    $candidate = $provisioner->prepareCanonical($request);

    self::assertSame($request, $candidate['request']);
    self::assertSame([$neighbor], $candidate['canonicalization']['canon_districts']);
    self::assertCount(2401, $candidate['canonical']['aggregate']['metadata']['compiled_surface']['hexes']);
    self::assertSame(0, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    self::assertSame(0, (int) $db->select('dc_forest_cave_district_sources')->countQuery()->execute()->fetchField());
  }

  public function testCanonicalCandidateRejectsAnExistingTransaction(): void {
    $db = $this->database();
    $provisioner = new ForestCaveDistrictProvisioner($db, $this->copies($db));
    $transaction = $db->startTransaction();
    try {
      $this->expectExceptionMessage('forest_cave_canonical_generation_inside_transaction');
      $provisioner->prepareCanonical([]);
    }
    finally {
      $transaction->rollBack();
    }
  }

  #[DataProvider('populationOutcomes')]
  public function testFreshCampaignApiBootstrapsOnlyAfterPopulation(bool $fail_population): void {
    $db = $this->database();
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    while (ForestCaveDistrictPlanner::proposesDownward('1', 'world', $district, 0)) {
      $district = H3SpatialHelper::h3GridDisk($district, 1)[1];
    }
    $population = $this->createMock(DistrictPopulationInterface::class);
    $population_call = $population->expects($this->once())->method('populate');
    if ($fail_population) {
      $population_call->willThrowException(new \RuntimeException('population unavailable'));
    }
    $queue_backend = $this->createMock(QueueInterface::class);
    $queue_backend->method('createItem')->willReturn(1);
    $factory = $this->createMock(QueueFactory::class);
    $factory->method('get')->willReturn($queue_backend);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $copies = $this->copies($db);
    $publisher = $this->publisher($db, $copies);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $provisioner = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $population,
      lock: $canonical_lock,
      publisher: $publisher,
    );
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $provisioner);
    $ledger = (new \ReflectionProperty(ForestCaveDistrictQueue::class, 'ledger'))->getValue($queue);
    $prefetch = new DistrictPredictivePrefetchService(
      $ledger,
      new DistrictGenerationQueueDispatcher($queue),
      $db,
    );
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('test-uuid');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')->willReturn(FALSE);
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturn($settings);
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->expects($this->once())->method('enrolCreator')->with(1, 7);
    $initialization = new CampaignInitializationService(
      $db, $uuid, $time, $logger,
      $this->createMock(ModuleExtensionList::class),
      $this->createMock(QuestGeneratorService::class),
      $this->createMock(CampaignNameGeneratorService::class),
      new CampaignClockService(),
      $this->createMock(StorylineQuestLifecycleService::class),
      config_factory: $config,
      campaignMembership: $membership,
      forestCaveDistrictQueue: $queue,
      districtPredictivePrefetch: $prefetch,
      districtQueueSubmission: $this->districtSubmission($db),
    );
    try {
      $campaign = $initialization->initializeCampaign(7, 'Forest', 'forest', 'normal', [
        'kind' => 'forest_cave', 'world_id' => 'world', 'district_h3' => $district,
        'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
      ]);
      $initialization->processForestCaveCampaignInitialization($this->takeCampaignInitializationItem());
    }
    catch (\RuntimeException $exception) {
      if (!$fail_population) {
        throw $exception;
      }
      $this->assertSame('population unavailable', $exception->getMessage());
      $this->assertSame(1, (int) $db->select('dc_campaigns')->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $db->select('dc_forest_cave_district_sources')->countQuery()->execute()->fetchField());
      return;
    }
    if ($fail_population) {
      $this->fail('A failed population must not create a ready campaign.');
    }
    $this->assertSame(1, $campaign);
    $state = json_decode($db->select('dc_campaigns', 'c')->fields('c', ['campaign_data'])->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('structural_ready', $state['init']['phase']);
    $this->assertNotSame('', $state['state']['active']['dungeon_id']);
    $this->assertSame('ready', $queue->status(1, 'world', 0, $district)['status']);
    $this->assertSame(19, (int) $db->select('dungeoncrawler_content_district_jobs')
      ->condition('campaign_id', 1)->countQuery()->execute()->fetchField());
  }

  public static function populationOutcomes(): array {
    return ['success' => [FALSE], 'failure' => [TRUE]];
  }

  #[DataProvider('stairSelectionOutcomes')]
  public function testFreshCampaignAndAdjacentWorkerUseRealActorAuthority(bool $selected_stairs): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dc_forest_cave_population} (campaign_id INTEGER, runtime_district_id TEXT, population_payload TEXT, payload_hash TEXT, created INTEGER, PRIMARY KEY (campaign_id, runtime_district_id))');
    $db->query('CREATE TABLE {dc_campaign_actor_runtime_state} (campaign_id INTEGER, actor_instance_id TEXT, entity_type TEXT, character_id INTEGER, room_id TEXT, entity_payload TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, actor_instance_id))');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, uid INTEGER, character_id INTEGER, instance_id TEXT, campaign_id INTEGER, type TEXT, role TEXT, name TEXT, level INTEGER, ancestry TEXT, class TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, experience_points INTEGER, portrait TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, character_data TEXT, state_data TEXT, status INTEGER, lifecycle_state TEXT, is_active INTEGER, joined INTEGER, updated INTEGER, created INTEGER, changed INTEGER)');
    $this->createConnectorTable($db);
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $districts = H3SpatialHelper::h3GridDisk($district, 8);
    $eligible = array_values(array_filter($districts, static fn(string $cell): bool =>
      ForestCaveDistrictPlanner::proposesDownward('1', 'world', $cell, 0) === $selected_stairs
      && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $cell, 1)
      && (!$selected_stairs || !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $cell, -1))
      && count(array_filter(H3SpatialHelper::h3GridDisk($cell, 1), static fn(string $neighbor): bool => $neighbor !== $cell
        && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $neighbor, 0)
        && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $neighbor, 1))) > 0
    ));
    $this->assertNotEmpty($eligible);
    $district = $eligible[0];
    $items = [];
    $backend = $this->createMock(QueueInterface::class);
    $backend->method('createItem')->willReturnCallback(static function (array $item) use (&$items): int { $items[] = $item; return count($items); });
    $factory = $this->createMock(QueueFactory::class);
    $factory->method('get')->willReturn($backend);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $uuid = $this->createMock(UuidInterface::class);
    $next = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$next): string { return 'test-uuid-' . ++$next; });
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $membership->expects($this->once())->method('enrolCreator')->with(1, 7);
    $authority = new ActorCommandProcessor($db, new DefinitionSchemaValidator(), $this->createMock(ActorDocumentConverter::class), $this->createMock(StateValidationService::class), $time, $uuid, new CampaignAuthorizationService($db, $membership));
    $definition = [
      'actor_id' => 'creature', 'version' => '1.0.0', 'display_name' => 'Forest creature', 'actor_type' => 'npc',
      'state_data' => ['name' => 'Forest creature', 'class' => 'creature', 'level' => 1, 'rarity' => 'common', 'traits' => ['forest'], 'portrait' => '/canonical/forest-creature.png', 'hex_footprint' => 1, 'description' => 'An original creature.', 'hp_current' => 12, 'max_hp' => 12, 'ac' => 16, 'spawn' => ['encounter_themes' => ['forest']]],
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturnCallback(static function (string $kind, array $filters) use ($definition): array {
      $definition['state_data']['traits'] = $filters['tags_any'];
      $definition['state_data']['spawn']['encounter_themes'] = $filters['tags_any'];
      return [[
        'family' => 'actor',
        'payload' => $definition,
        'definition_id' => 'creature',
        'version' => '1.0.0',
        'label' => 'Forest creature',
        'level' => 1,
        'rarity' => 'common',
        'tags' => $filters['tags_any'],
      ]];
    });
    $definitions->method('requireCanonicalDefinitionRef')->willReturn([
      'definition_id' => 'creature',
      'version' => '1.0.0',
    ]);
    $definitions->method('definitionPayload')->willReturnCallback(static function () use ($definition): array {
      return $definition;
    });
    $population = new DistrictPopulationService(
      $db,
      new ActorCandidateResolver($definitions),
      new ActorInstantiationService($db, $definitions, $authority),
    );
    $copies = $this->copies($db);
    $publisher = $this->publisher($db, $copies);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $provisioner = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $population,
      new ConnectorDefinitionService($db),
      lock: $canonical_lock,
      publisher: $publisher,
    );
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $provisioner);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')->willReturn(FALSE);
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturn($settings);
    $initialization = new CampaignInitializationService(
      $db, $uuid, $time, $logger, $this->createMock(ModuleExtensionList::class),
      $this->createMock(QuestGeneratorService::class), $this->createMock(CampaignNameGeneratorService::class),
      new CampaignClockService(), $this->createMock(StorylineQuestLifecycleService::class),
      config_factory: $config, campaignMembership: $membership, forestCaveDistrictQueue: $queue,
      districtQueueSubmission: $this->districtSubmission($db),
    );
    $campaign = $initialization->initializeCampaign(7, 'Forest', 'forest', 'normal', [
      'kind' => 'forest_cave', 'world_id' => 'world', 'district_h3' => $district,
      'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
    ]);
    $initialization->processForestCaveCampaignInitialization($this->takeCampaignInitializationItem());
    $this->assertSame('ready', $queue->status($campaign, 'world', 0, $district)['status']);
    $campaign_payload = json_decode(
      (string) $db->select('dc_campaigns', 'c')->fields('c', ['campaign_data'])->condition('id', $campaign)->execute()->fetchField(),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $this->assertSame(
      'forest-cave-generated-v1',
      $campaign_payload['profile']['content_profile_id'] ?? NULL,
      json_encode($campaign_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );
    if ($selected_stairs) {
      $this->assertSame('ready', $queue->status($campaign, 'world', -1, $district)['status']);
      $this->assertSame(2, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    }
    $proposal = $this->proposalForTuple($db, 'world', 0, $district);
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(CampaignCharacterRuntimeResolverService::class, 'database'))->setValue($resolver, $db);
    $arrival = new \ReflectionMethod(CampaignCharacterRuntimeResolverService::class, 'resolveRuntimeLocationFields');
    $placed = $arrival->invoke($resolver, $campaign, NULL, (object) ['campaign_id' => 0], []);
    $this->assertSame($proposal['entrance_cell'], $placed['position_h3']);
    $this->assertSame('world', $placed['position_world_id']);
    $this->assertSame(0, $placed['position_level_id']);
    $this->assertSame($placed, $arrival->invoke($resolver, $campaign, $placed, (object) [], []));
    $db->update('dungeoncrawler_content_district_jobs')->fields(['status' => 'pending', 'readiness_status' => 'pending'])
      ->condition('campaign_id', $campaign)->condition('level_id', 0)->condition('h3_r10', $district)->execute();
    try {
      $arrival->invoke($resolver, $campaign, NULL, (object) [], []);
      $this->fail('PC entry must require ready canonical generated content.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('forest_cave_pc_launch_district_not_ready', $exception->getMessage());
    }
    $db->update('dungeoncrawler_content_district_jobs')->fields(['status' => 'ready', 'readiness_status' => 'ready'])
      ->condition('campaign_id', $campaign)->condition('level_id', 0)->condition('h3_r10', $district)->execute();
    $pc_record = $placed + ['instance_id' => 'pc-test', 'name' => 'Original player', 'state_data' => '{}'];
    $this->assertSame(0, (int) $db->select('dc_campaign_actor_runtime_state')
      ->condition('actor_instance_id', 'pc-test')->countQuery()->execute()->fetchField(),
      'PC entry must not write the retired actor runtime state table.');
    $neighbor = array_values(array_filter(H3SpatialHelper::h3GridDisk($district, 1), static fn(string $cell): bool =>
      $cell !== $district
      && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $cell, 0)
      && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $cell, 1)
    ))[0];
    $queued_before_neighbor = count($items);
    $queue->enqueueInitial($campaign, 'world', $neighbor, 'seed', 1, ForestCaveDistrictQueue::POPULATION_RULE);
    $neighbors = array_slice($items, $queued_before_neighbor);
    $count = count($items);
    $queue->process($neighbors[0]);
    $this->assertSame($count, count($items), 'Workers must not recursively expand districts.');
    $this->assertSame('ready', $queue->status($campaign, 'world', 0, $neighbors[0]['request']['district_h3'])['status']);
    $this->assertSame($selected_stairs ? 3 : 2, (int) $db->select('dc_forest_cave_population')->countQuery()->execute()->fetchField());
    $this->assertGreaterThan(0, (int) $db->select('dc_campaign_characters')->countQuery()->execute()->fetchField());
    $this->assertSame(
      0,
      (int) $db->select('dc_campaign_actor_runtime_state')->countQuery()->execute()->fetchField(),
      'Actors are authoritative in dc_campaign_characters; the runtime state table is retired.',
    );
    if (!$selected_stairs) {
      $initial_id = $queue->status($campaign, 'world', 0, $district)['runtime_district_id'];
      $neighbor_id = $queue->status($campaign, 'world', 0, $neighbors[0]['request']['district_h3'])['runtime_district_id'];
      $db->update('dc_campaign_maps')->fields(['map_context_id' => 'different-context'])->condition('dungeon_id', $neighbor_id)->execute();
      $target_district = (string) $neighbors[0]['request']['district_h3'];
      $target_proposal = $this->proposalForTuple($db, 'world', 0, $target_district);
      $target_cells = array_fill_keys($target_proposal['transition_cells'], TRUE);
      $from_cell = $to_cell = NULL;
      foreach ($proposal['transition_cells'] as $source_cell) {
        foreach (array_slice(H3SpatialHelper::h3GridDisk($source_cell, 1), 1) as $candidate) {
          if (isset($target_cells[$candidate])) {
            $from_cell = $source_cell;
            $to_cell = $candidate;
            break 2;
          }
        }
      }
      $this->assertNotNull($from_cell);
      $this->assertNotNull($to_cell);
      $positions = new NativeRoomPositionResolver($db);
      $actor_position = $positions->findTuple($campaign, 'world', 0, $from_cell) + [
        'id' => 999, 'instance_id' => 'hero', 'world_id' => 'world', 'level_id' => 0,
      ];
      $native_scopes = new NativeH3ScopeService(
        $db, new CampaignAuthorizationService($db, $membership),
        $this->createMock(CampaignRuntimeStateStore::class), $this->createMock(EncounterStateService::class),
        $this->createMock(CanonicalProjectionService::class), $positions, $this->createMock(NativeH3DistrictLoader::class),
        new DistrictJobLedger($db, $lock),
      );
      $movement = new NativeHexMovementService($db, $native_scopes, new MovementResolverService(new HexUtilityService()));
      $route = $movement->planMove($campaign, 'hero', $to_cell, 5, $actor_position);
      $this->assertArrayNotHasKey('error', $route, 'Ready adjacent footprints must support native horizontal movement across map contexts.');
      $this->assertSame($neighbor_id, $route['destination']['dungeon_id']);
      $this->assertSame(0, $route['destination']['level_id']);
      $this->assertNotEmpty($route['h3_path']);
      $this->assertSame(5, $route['cost']);
    }
  }

  public static function stairSelectionOutcomes(): array {
    return ['horizontal only' => [FALSE], 'selected paired stairs' => [TRUE]];
  }

  public function testGeneratedSourceAndCopyAreCampaignOwned(): void {
    $db = $this->database();
    $copies = $this->copies($db);
    $population = $this->createMock(DistrictPopulationInterface::class);
    $population->expects($this->once())->method('populate')->with(
      $this->anything(), $this->isType('string'),
      $this->callback(static fn(array $proposal): bool => $proposal['profile'] === 'forest' && $proposal['protected_cells'] !== []),
    );
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $population,
      lock: $canonical_lock,
      publisher: $this->publisher($db, $copies),
    );
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $campaign = 1;
    while (ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 0)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 1)) {
      $campaign++;
    }
    $request = ['campaign_id' => $campaign, 'world_id' => 'world', 'level_id' => 0, 'district_h3' => $district, 'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE];
    $runtime = $service->provision($request);
    $this->assertSame($runtime, $service->provision($request));
    $service->populate($request, $runtime);
    $this->assertSame(1, (int) $db->select('dungeoncrawler_content_district_copy_packages')->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertCount(2401, $db->select('dungeoncrawler_content_h3_room_cells')->fields('dungeoncrawler_content_h3_room_cells', ['h3_index'])->execute()->fetchCol());
    $row = $db->select('dc_campaign_districts', 'd')->fields('d')->execute()->fetchAssoc();
    $this->assertNotSame('', $row['description']);
    $layout = json_decode($row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $objects = array_filter($layout['hexes'], static fn(array $hex): bool => !empty($hex['objects']));
    $this->assertNotEmpty($objects);
    $this->assertNotSame('', reset($objects)['objects'][0]['description']);
  }

  public function testPublishedCanonicalTupleIsReusedWithCampaignScopedManifests(): void {
    $db = $this->database();
    $copies = $this->copies($db);
    $publisher = $this->publisher($db, $copies);
    $publisher->expects($this->once())->method('publish')->willReturnCallback(
      function (array $snapshot) use ($db, $copies): array {
        $published = $snapshot['canonical'];
        $metadata = $published['aggregate']['metadata'];
        unset($metadata['generated_campaign_id']);
        $metadata['canonical_scope'] = \Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED;
        $metadata['forest_cave_proposal'] = $snapshot['proposal'];
        $published['aggregate']['metadata'] = $metadata;
        $source_id = (string) $published['source']['dungeon_id'];
        $version_id = (string) $published['source']['version_id'];
        $request = $snapshot['request'];
        $db->merge('dungeoncrawler_content_dungeons')->keys([
          'dungeon_id' => $source_id,
        ])->fields([
          'world_id' => $request['world_id'],
          'level_id' => $request['level_id'],
          'district_h3' => $request['district_h3'],
          'h3_resolution' => H3SpatialHelper::DISTRICT_RESOLUTION,
          'publication_status' => 'published',
          'published_version_id' => $version_id,
          'created' => 1700000000,
          'updated' => 1700000000,
        ])->execute();
        return $copies->storePublishedPackage($published, 1700000000);
      },
    );
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      lock: $canonical_lock,
      publisher: $publisher,
    );
    $district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $request = [
      'campaign_id' => 1,
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => $district,
      'seed' => 'seed',
      'party_level' => 1,
      'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
    ];
    $service->provision($request);
    $request['campaign_id'] = 2;
    $service->provision($request);

    $this->assertSame(1, (int) $db->select('dungeoncrawler_content_district_copy_packages')->countQuery()->execute()->fetchField());
    $manifest_ids = $db->select('dc_forest_cave_district_sources', 's')
      ->fields('s', ['source_id'])
      ->orderBy('campaign_id')
      ->execute()
      ->fetchCol();
    $this->assertCount(2, $manifest_ids);
    $this->assertNotSame($manifest_ids[0], $manifest_ids[1]);
  }

  public function testUntraversableStoredSourceIsRejectedBeforePackageOrCopy(): void {
    $db = $this->database();
    $copies = $this->copies($db);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $publisher = $this->publisher($db, $copies);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      lock: $canonical_lock,
      publisher: $publisher,
    );
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $campaign = 1;
    while (ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 0)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 1)) {
      $campaign++;
    }
    $request = ['campaign_id' => $campaign, 'world_id' => 'world', 'level_id' => 0, 'district_h3' => $district, 'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE];
    $service->provision($request);
    $db->truncate('dc_campaign_maps')->execute();
    $db->truncate('dc_campaign_districts')->execute();
    $payload = $db->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['version_id', 'package_payload'])
      ->condition('world_id', 'world')
      ->condition('level_id', 0)
      ->condition('district_h3', $district)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $snapshot = json_decode((string) $payload['package_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($snapshot['published']['aggregate']['metadata']['compiled_surface']['hexes'] as &$hex) {
      if (isset($hex['terrain_type'])) {
        $hex['terrain_type'] = 'wall';
      }
      if (isset($hex['passable'])) {
        $hex['passable'] = FALSE;
      }
    }
    unset($hex);
    $encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $db->update('dungeoncrawler_content_district_copy_packages')
      ->fields(['package_payload' => $encoded])
      ->condition('version_id', $payload['version_id'])
      ->execute();
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      lock: $canonical_lock,
      publisher: $publisher,
    );
    try {
      $service->provision($request);
      $this->fail('An untraversable stored district must not be packaged or copied.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('forest_cave_district_contract_failed:', $exception->getMessage());
      $this->assertStringContainsString('district_compile_ground_not_passable', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField(), 'no runtime map copy may be created');
    $this->assertSame(0, (int) $db->select('dc_campaign_districts')->countQuery()->execute()->fetchField(), 'no runtime district copy may be created');
  }

  public function testAdjacentCavesHavePassableNativeBorderAndPhysicalPaths(): void {
    $db = $this->database();
    $copies = $this->copies($db);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      lock: $canonical_lock,
      publisher: $this->publisher($db, $copies),
    );
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $first = H3SpatialHelper::h3CellParent($entry, 10);
    $second = H3SpatialHelper::h3GridDisk($first, 1)[1];
    $campaign = 1;
    while (ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $first, -1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $first, 0)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $second, -1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $second, 0)) {
      $campaign++;
    }
    foreach ([$first, $second] as $cell) {
      $service->provision(['campaign_id' => $campaign, 'world_id' => 'world', 'level_id' => -1, 'district_h3' => $cell, 'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE]);
    }
    $first_proposal = $this->proposalForTuple($db, 'world', -1, $first);
    $second_proposal = $this->proposalForTuple($db, 'world', -1, $second);
    $this->assertSame('cave', $first_proposal['profile']);
    $this->assertNotEmpty(array_filter($first_proposal['cells'], static fn(array $cell): bool => $cell['role'] === 'wall' && !$cell['passable']));
    $target = array_fill_keys($second_proposal['transition_cells'], TRUE);
    $linked = FALSE;
    $border_a = $border_b = '';
    foreach ($first_proposal['transition_cells'] as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (isset($target[$neighbor])) {
          $linked = TRUE;
          $border_a = $cell;
          $border_b = $neighbor;
          break 2;
        }
      }
    }
    $this->assertTrue($linked, 'Adjacent cave districts need matching passable native cells.');
    $rooms = [];
    $native = ['display_resolution' => 14, 'room_dungeons' => [], 'cells_by_room' => []];
    foreach ([$border_a, $border_b] as $index => $cell) {
      $row = $db->select('dc_campaign_districts', 'd')->fields('d')->orderBy('rowid')->range($index, 1)->execute()->fetchAssoc();
      $layout = json_decode($row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $hex = array_column($layout['hexes'], NULL, 'h3_index_res14')[$cell];
      $display = $index === 0 ? ['q' => 0, 'r' => 0] : H3SpatialHelper::h3CellOffset($border_a, $border_b);
      $room_id = $row['room_id'];
      $rooms[] = ['room_id' => $room_id, 'obstacles' => []] + $layout;
      $native['room_dungeons'][$room_id] = $room_id;
      $native['cells_by_room'][$room_id] = [$cell => implode(':', [$hex['q'], $hex['r'], $display['q'], $display['r']])];
    }
    $movement = new MovementResolverService(new HexUtilityService());
    $scope = $movement->buildNativeH3MovementScope($native, $rooms, TRUE);
    $route = $movement->findMovementPath(['q' => 0, 'r' => 0], $display, $scope, 20, [], 0, 'land');
    $this->assertArrayNotHasKey('error', $route);
    $this->assertSame(5, $route['cost']);
    foreach ($proposals as $proposal) {
      $by_cell = array_column($proposal['cells'], NULL, 'h3_index');
      $seen = [$proposal['entrance_cell'] => TRUE];
      $pending = [$proposal['entrance_cell']];
      for ($i = 0; $i < count($pending); $i++) {
        foreach (array_slice(H3SpatialHelper::h3GridDisk($pending[$i], 1), 1) as $neighbor) {
          if (!isset($seen[$neighbor]) && !empty($by_cell[$neighbor]['passable'])) {
            $seen[$neighbor] = TRUE;
            $pending[] = $neighbor;
          }
        }
      }
      foreach ($proposal['transition_cells'] as $cell) {
        $this->assertTrue($by_cell[$cell]['passable']);
        $this->assertContains($cell, $proposal['protected_cells']);
        $this->assertArrayHasKey($cell, $seen, 'Cave transition must be reachable over physical floor.');
      }
    }
  }

  public function testSelectedDownwardProposalCreatesAtomicCanonicalPair(): void {
    $db = $this->database();
    $this->createConnectorTable($db);
    $district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $campaign = 1;
    while (!ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 0)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, -1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 1)) {
      $campaign++;
    }
    $backend = $this->createMock(QueueInterface::class);
    $backend->method('createItem')->willReturn(1);
    $factory = $this->createMock(QueueFactory::class);
    $factory->method('get')->willReturn($backend);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $population = $this->createMock(DistrictPopulationInterface::class);
    $population->expects($this->exactly(2))->method('populate');
    $authority = new ConnectorDefinitionService($db);
    $copies = $this->copies($db);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $population,
      $authority,
      lock: $canonical_lock,
      publisher: $this->publisher($db, $copies),
    );
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $service);
    $queue->provisionInitial($campaign, 'world', $district, 'seed', 1, ForestCaveDistrictQueue::POPULATION_RULE);
    $upper = $queue->status($campaign, 'world', 0, $district);
    $lower = $queue->status($campaign, 'world', -1, $district);
    $this->assertSame('ready', $upper['status']);
    $this->assertSame('ready', $lower['status']);
    $this->assertSame(2, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertSame(2, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    $upper_proposal = $this->proposalForTuple($db, 'world', 0, $district);
    $lower_proposal = $this->proposalForTuple($db, 'world', -1, $district);
    $path = $upper_proposal['stairs']['down'];
    $this->assertSame($path, $lower_proposal['stairs']['up']);
    foreach ([$upper_proposal, $lower_proposal] as $proposal) {
      $cells = array_column($proposal['cells'], NULL, 'h3_index');
      $blocked = array_fill_keys(array_column($proposal['obstacles'], 'h3_index'), TRUE);
      $seen = [$proposal['entrance_cell'] => TRUE];
      $pending = [$proposal['entrance_cell']];
      for ($i = 0; $i < count($pending); $i++) {
        foreach (array_slice(H3SpatialHelper::h3GridDisk($pending[$i], 1), 1) as $next) {
          if (!isset($seen[$next]) && !isset($blocked[$next]) && !empty($cells[$next]['passable'])) {
            $seen[$next] = TRUE;
            $pending[] = $next;
          }
        }
      }
      foreach ($path as $cell) {
        $this->assertArrayHasKey($cell, $seen, 'Every stair cell must be physically reachable.');
        $this->assertContains($cell, $proposal['protected_cells']);
      }
    }
    $transfer = $path[count($path) - 1];
    $down = $authority->resolveCampaignLevelTransition($campaign, 'world', 0, -1, $transfer, [$upper['runtime_district_id']], [$lower['runtime_district_id']]);
    $up = $authority->resolveCampaignLevelTransition($campaign, 'world', -1, 0, $transfer, [$lower['runtime_district_id']], [$upper['runtime_district_id']]);
    $this->assertSame($lower['runtime_district_id'], $down['dungeon_id']);
    $this->assertSame($upper['runtime_district_id'], $up['dungeon_id']);
    $ids = $db->select('dc_campaign_connections', 'c')
      ->fields('c', ['connection_id'])
      ->condition('campaign_id', $campaign)
      ->orderBy('from_level_id', 'DESC')
      ->execute()
      ->fetchCol();
    $this->assertCount(2, $ids);
    $db->update('dc_campaign_connections')->fields(['state' => 'locked', 'is_passable' => 0])->condition('connection_id', $ids[0])->execute();
    $transaction = $db->startTransaction();
    $this->assertSame($ids, $authority->saveCampaignCanonicalPairedStairs($campaign, $upper['runtime_district_id'], $lower['runtime_district_id']));
    unset($transaction);
    $this->assertSame('locked', $db->select('dc_campaign_connections', 'c')->fields('c', ['state'])->condition('connection_id', $ids[0])->execute()->fetchField());
    $this->expectExceptionMessage('0 valid stair connectors');
    $authority->resolveCampaignLevelTransition($campaign, 'world', 0, -1, $transfer, [$upper['runtime_district_id']], [$lower['runtime_district_id']]);
  }

  public function testDistrictOpensToAdjacentLevelsAboveAndBelow(): void {
    $db = $this->database();
    $this->createConnectorTable($db);
    $district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $campaign = 1;
    while (!ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 0)
      || !ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, -1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 2)) {
      $campaign++;
    }
    $backend = $this->createMock(QueueInterface::class);
    $backend->method('createItem')->willReturn(1);
    $factory = $this->createMock(QueueFactory::class);
    $factory->method('get')->willReturn($backend);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $population = $this->createMock(DistrictPopulationInterface::class);
    $population->expects($this->exactly(3))->method('populate');
    $authority = new ConnectorDefinitionService($db);
    $copies = $this->copies($db);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $population,
      $authority,
      lock: $canonical_lock,
      publisher: $this->publisher($db, $copies),
    );
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $service);
    $queue->provisionInitial($campaign, 'world', $district, 'seed', 1, ForestCaveDistrictQueue::POPULATION_RULE);
    $upper = $queue->status($campaign, 'world', 1, $district);
    $forest = $queue->status($campaign, 'world', 0, $district);
    $lower = $queue->status($campaign, 'world', -1, $district);
    foreach ([$upper, $forest, $lower] as $layer) {
      $this->assertSame('ready', $layer['status']);
    }
    $this->assertSame(3, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertSame(4, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    $proposal_up = $this->proposalForTuple($db, 'world', 1, $district);
    $proposal_forest = $this->proposalForTuple($db, 'world', 0, $district);
    $proposal_down = $this->proposalForTuple($db, 'world', -1, $district);
    $this->assertSame('cave', $proposal_up['profile']);
    $this->assertSame('forest', $proposal_forest['profile']);
    $this->assertSame('cave', $proposal_down['profile']);
    $path_up = $proposal_up['stairs']['down'];
    $path_down = $proposal_forest['stairs']['down'];
    $this->assertGreaterThanOrEqual(5, count($path_up));
    $this->assertLessThanOrEqual(20, count($path_up));
    $this->assertGreaterThanOrEqual(5, count($path_down));
    $this->assertLessThanOrEqual(20, count($path_down));
    $this->assertSame($path_up, $proposal_forest['stairs']['up']);
    $this->assertSame($path_down, $proposal_down['stairs']['up']);
    $this->assertNotSame($path_up, $path_down);
    $this->assertSame([], $proposal_up['stairs']['up'] ?? []);
    $this->assertSame([], $proposal_down['stairs']['down'] ?? []);
    $by_level = [
      1 => ['canonical' => $this->packageForTuple($db, 'world', 1, $district)['published'], 'proposal' => $proposal_up],
      0 => ['canonical' => $this->packageForTuple($db, 'world', 0, $district)['published'], 'proposal' => $proposal_forest],
      -1 => ['canonical' => $this->packageForTuple($db, 'world', -1, $district)['published'], 'proposal' => $proposal_down],
    ];
    $cases = [
      [1, 'down', 0],
      [0, 'down', 0],
      [0, 'up', 20],
      [-1, 'up', 20],
    ];
    foreach ($cases as [$level, $direction, $base]) {
      $hexes = array_column($by_level[$level]['canonical']['aggregate']['metadata']['compiled_surface']['hexes'], NULL, 'h3_index_res14');
      $transition = array_values(array_filter(
        $by_level[$level]['proposal']['vertical_transitions'],
        static fn(array $item): bool => $item['direction'] === $direction,
      ))[0];
      foreach ($transition['path_h3'] as $step => $cell) {
        $hex = $hexes[$cell];
        $this->assertNotSame('stairs', $hex['terrain_type']);
        $this->assertTrue($hex['passable']);
        $this->assertSame($transition['elevations_ft'][$step], $hex['elevation_ft']);
      }
    }
    foreach ($by_level as $snapshot) {
      $proposal = $snapshot['proposal'];
      $cells = array_column($proposal['cells'], NULL, 'h3_index');
      $blocked = array_fill_keys(array_column($proposal['obstacles'], 'h3_index'), TRUE);
      $seen = [$proposal['entrance_cell'] => TRUE];
      $pending = [$proposal['entrance_cell']];
      for ($i = 0; $i < count($pending); $i++) {
        foreach (array_slice(H3SpatialHelper::h3GridDisk($pending[$i], 1), 1) as $next) {
          if (!isset($seen[$next]) && !isset($blocked[$next]) && !empty($cells[$next]['passable'])) {
            $seen[$next] = TRUE;
            $pending[] = $next;
          }
        }
      }
      foreach ($proposal['stairs'] as $path) {
        foreach ($path as $cell) {
          $this->assertArrayHasKey($cell, $seen, 'Every stair cell must be physically reachable.');
          $this->assertContains($cell, $proposal['protected_cells']);
          $this->assertArrayNotHasKey($cell, $blocked);
        }
      }
    }
    $transitions = [
      [0, 1, $forest, $upper, $path_up, 1],
      [1, 0, $upper, $forest, $path_up, 0],
      [0, -1, $forest, $lower, $path_down, -1],
      [-1, 0, $lower, $forest, $path_down, 0],
    ];
    foreach ($transitions as [$from_level, $to_level, $from, $to, $path, $expected_level]) {
      $result = $authority->resolveCampaignLevelTransition(
        $campaign, 'world', $from_level, $to_level, end($path),
        [$from['runtime_district_id']], [$to['runtime_district_id']],
      );
      $this->assertSame($to['runtime_district_id'], $result['dungeon_id']);
      $this->assertSame($expected_level, $result['level_id']);
    }
    foreach ($transitions as [$from_level, $to_level, $from, $to]) {
      $this->assertSame(1, (int) $db->select('dc_campaign_connections', 'c')
        ->condition('campaign_id', $campaign)->condition('world_id', 'world')
        ->condition('kind', 'elevation_transition')->condition('from_level_id', $from_level)->condition('to_level_id', $to_level)
        ->condition('dungeon_id', $from['runtime_district_id'])->condition('to_dungeon_id', $to['runtime_district_id'])
        ->countQuery()->execute()->fetchField());
    }
    foreach ([[$upper, $forest], [$forest, $lower]] as [$upper_layer, $lower_layer]) {
      $transaction = $db->startTransaction();
      $ids = $authority->saveCampaignCanonicalPairedStairs($campaign, $upper_layer['runtime_district_id'], $lower_layer['runtime_district_id']);
      unset($transaction);
      $this->assertCount(2, $ids);
      $this->assertSame(4, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    }
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, is_active INTEGER)');
    $forest_hexes = array_column($by_level[0]['canonical']['aggregate']['metadata']['compiled_surface']['hexes'], NULL, 'h3_index_res14');
    $origin = $forest_hexes[$path_up[1]];
    $target = $forest_hexes[$path_up[2]];
    $offset = H3SpatialHelper::h3CellOffset($path_up[1], $path_up[2]);
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn([
      'world_id' => 'world', 'level_id' => 0, 'dungeon_ids' => [$forest['runtime_district_id']],
      'adjacent_dungeon_ids' => [1 => [$upper['runtime_district_id']]], 'display_resolution' => 14,
      'room_dungeons' => [$forest['runtime_district_id'] => $forest['runtime_district_id']],
      'cells_by_room' => [$forest['runtime_district_id'] => [
        $path_up[1] => implode(':', [$origin['q'], $origin['r'], 0, 0]),
        $path_up[2] => implode(':', [$target['q'], $target['r'], $offset['q'], $offset['r']]),
      ]],
    ]);
    $native_movement = new NativeHexMovementService(
      $db, $scopes, new MovementResolverService(new HexUtilityService()),
    );
    $planned = $native_movement->planMove($campaign, 'hero', $path_up[2], 25, [
      'id' => 999, 'instance_id' => 'hero', 'h3_index' => $path_up[1], 'dungeon_id' => $forest['runtime_district_id'],
      'world_id' => 'world', 'level_id' => 0, 'level_q' => $origin['q'], 'level_r' => $origin['r'],
    ]);
    $this->assertArrayNotHasKey('error', $planned);
    $this->assertSame($forest['runtime_district_id'], $planned['destination']['dungeon_id']);
    $this->assertSame(0, $planned['destination']['level_id']);
    $this->assertSame($path_up[2], $planned['destination']['h3_index_res14']);
    $this->assertSame(5, $planned['cost']);
    $upward_connection = $db->select('dc_campaign_connections', 'c')->fields('c', ['connection_id'])
      ->condition('from_level_id', 1)->condition('to_level_id', 0)->execute()->fetchField();
    $db->update('dc_campaign_connections')->fields(['world_id' => 'conflict'])->condition('connection_id', $upward_connection)->execute();
    $transaction = $db->startTransaction();
    try {
      $authority->saveCampaignCanonicalPairedStairs($campaign, $upper['runtime_district_id'], $forest['runtime_district_id']);
      $this->fail('A conflicting upward retry must not overwrite an existing connector.');
    }
    catch (\RuntimeException $exception) {
      $transaction->rollBack();
      $this->assertSame('campaign_canonical_stairs_connector_conflict', $exception->getMessage());
    }
  }

  public function testPairedAuthorityFailureRollsBackBothDistricts(): void {
    $db = $this->database();
    $district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $campaign = 1;
    while (!ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 0)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, -1)
      || ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $district, 1)) {
      $campaign++;
    }
    $backend = $this->createMock(QueueInterface::class);
    $backend->method('createItem')->willReturn(1);
    $factory = $this->createMock(QueueFactory::class);
    $factory->method('get')->willReturn($backend);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $authority = $this->createMock(ConnectorDefinitionService::class);
    $authority->method('saveCampaignCanonicalPairedStairs')->willThrowException(new \RuntimeException('pair rejected'));
    $copies = $this->copies($db);
    $canonical_lock = $this->createMock(LockBackendInterface::class);
    $canonical_lock->method('acquire')->willReturn(TRUE);
    $service = new ForestCaveDistrictProvisioner(
      $db,
      $copies,
      $this->createMock(DistrictPopulationInterface::class),
      $authority,
      lock: $canonical_lock,
      publisher: $this->publisher($db, $copies),
    );
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $service);
    try {
      $queue->provisionInitial($campaign, 'world', $district, 'seed', 1, ForestCaveDistrictQueue::POPULATION_RULE);
      $this->fail('A failed pair must not leave either district ready.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('pair rejected', $exception->getMessage());
    }
    $this->assertSame('failed', $queue->status($campaign, 'world', 0, $district)['status']);
    $this->assertNull($queue->status($campaign, 'world', -1, $district));
    $this->assertSame(0, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_forest_cave_district_sources')->countQuery()->execute()->fetchField());
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_forest_cave_district_sources} (source_id TEXT PRIMARY KEY, campaign_id INTEGER, source_payload TEXT, payload_hash TEXT, created INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, uid INTEGER, name TEXT, status TEXT, theme TEXT, difficulty TEXT, campaign_data TEXT, created INTEGER, changed INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_initialization_steps} (campaign_id INTEGER, operation_uuid TEXT, step_name TEXT, step_status TEXT, details TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, source_version_id TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, campaign_id INTEGER, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER, publication_status TEXT, published_version_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_copy_packages} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER, hex_size_meters REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    return $db;
  }

  private function createConnectorTable(Connection $db): void {
    $db->query('CREATE TABLE {dc_campaign_connections} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, trap_data TEXT, lock_data TEXT, requirements_data TEXT, description TEXT, travel_cost INTEGER, is_discovered INTEGER, is_passable INTEGER, source_connection_id TEXT, created INTEGER, updated INTEGER)');
  }

  private function copies(Connection $db): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService($db, new CanonicalRoomProjectionService($db), $this->createMock(QueueFactory::class), $this->createMock(InventoryManagementService::class), $this->createMock(ConnectorDefinitionService::class));
  }

  private function publisher(Connection $db, PublishedDistrictCopyService $copies): ForestCaveCanonicalPublisher {
    $publisher = $this->createMock(ForestCaveCanonicalPublisher::class);
    $publisher->method('publish')->willReturnCallback(static function (array $snapshot) use ($db, $copies): array {
      $published = $snapshot['canonical'];
      $metadata = $published['aggregate']['metadata'];
      unset($metadata['generated_campaign_id']);
      $metadata['canonical_scope'] = \Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED;
      $metadata['forest_cave_proposal'] = $snapshot['proposal'];
      $published['aggregate']['metadata'] = $metadata;
      $source_id = (string) $published['source']['dungeon_id'];
      $version_id = (string) $published['source']['version_id'];
      $request = $snapshot['request'];
      $db->insert('dungeoncrawler_content_dungeons')->fields([
        'dungeon_id' => $source_id,
        'world_id' => $request['world_id'],
        'level_id' => $request['level_id'],
        'district_h3' => $request['district_h3'],
        'h3_resolution' => H3SpatialHelper::DISTRICT_RESOLUTION,
        'publication_status' => 'published',
        'published_version_id' => $version_id,
        'created' => 1700000000,
        'updated' => 1700000000,
      ])->execute();
      return $copies->storePublishedPackage($published, 1700000000);
    });
    return $publisher;
  }

  private function districtSubmission(Connection $db): DistrictQueueSubmission {
    $queue = $this->createMock(QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(function (mixed $item): int {
      if (!is_array($item)) {
        throw new \InvalidArgumentException('district_queue_test_item_invalid');
      }
      $this->submittedDistrictItems[] = $item;
      return count($this->submittedDistrictItems);
    });
    return new DistrictQueueSubmission(
      $db,
      $queue,
      new DistrictQueueLauncher($db),
    );
  }

  private function takeCampaignInitializationItem(): array {
    foreach ($this->submittedDistrictItems as $index => $item) {
      if (($item['kind'] ?? NULL) === \Drupal\dungeoncrawler_content\Plugin\QueueWorker\ForestCaveCampaignInitializationQueueWorker::ITEM_KIND) {
        array_splice($this->submittedDistrictItems, $index, 1);
        return $item;
      }
    }
    throw new \RuntimeException('forest_cave_campaign_init_queue_item_missing');
  }

  private function proposalForTuple(Connection $db, string $world_id, int $level_id, string $district_h3): array {
    $package = $this->packageForTuple($db, $world_id, $level_id, $district_h3);
    $proposal = $package['published']['aggregate']['metadata']['forest_cave_proposal'] ?? NULL;
    if (!is_array($proposal)) {
      throw new \RuntimeException('forest_cave_test_population_proposal_missing');
    }
    return $proposal;
  }

  private function packageForTuple(Connection $db, string $world_id, int $level_id, string $district_h3): array {
    $payload = $db->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['package_payload'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('district_h3', $district_h3)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $package = is_string($payload) ? json_decode($payload, TRUE) : NULL;
    if (!is_array($package)) {
      throw new \RuntimeException('forest_cave_test_canonical_package_missing');
    }
    return $package;
  }

}
