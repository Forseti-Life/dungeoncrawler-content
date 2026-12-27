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
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDefinitionGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictActorPopulationService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisioner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCavePopulationInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCavePopulationService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class ForestCaveDistrictProvisionerTest extends UnitTestCase {

  #[DataProvider('populationOutcomes')]
  public function testFreshCampaignApiBootstrapsOnlyAfterPopulation(bool $fail_population): void {
    $db = $this->database();
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    while (ForestCaveDistrictPlanner::proposesDownward('1', 'world', $district, 0)) {
      $district = H3SpatialHelper::h3GridDisk($district, 1)[1];
    }
    $population = $this->createMock(ForestCavePopulationInterface::class);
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
    $provisioner = new ForestCaveDistrictProvisioner($db, $this->copies($db), $population);
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $provisioner);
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
    );
    try {
      $campaign = $initialization->initializeCampaign(7, 'Forest', 'forest', 'normal', [
        'kind' => 'forest_cave', 'world_id' => 'world', 'district_h3' => $district,
        'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
      ]);
    }
    catch (\RuntimeException $exception) {
      if (!$fail_population) {
        throw $exception;
      }
      $this->assertSame('population unavailable', $exception->getMessage());
      $this->assertSame(0, (int) $db->select('dc_campaigns')->countQuery()->execute()->fetchField());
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
      'state_data' => ['name' => 'Forest creature', 'class' => 'creature', 'level' => 1, 'hex_footprint' => 1, 'description' => 'An original creature.', 'hp_current' => 12, 'max_hp' => 12, 'ac' => 16, 'spawn' => ['encounter_themes' => ['forest']]],
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturnCallback(static function (string $kind, array $filters) use ($definition): array {
      $definition['state_data']['spawn']['encounter_themes'] = $filters['tags_any'];
      return [['payload' => $definition, 'definition_id' => 'creature']];
    });
    $planner = new DistrictActorPopulationService($definitions, new CanonicalDefinitionGenerationService($this->createMock(CanonicalGenerationService::class), $definitions));
    $population = new ForestCavePopulationService($db, $planner, $authority);
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, new ForestCaveDistrictProvisioner($db, $this->copies($db), $population, new ConnectorDefinitionService($db)));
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
    );
    $campaign = $initialization->initializeCampaign(7, 'Forest', 'forest', 'normal', [
      'kind' => 'forest_cave', 'world_id' => 'world', 'district_h3' => $district,
      'seed' => 'seed', 'party_level' => 1, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
    ]);
    $this->assertSame('ready', $queue->status($campaign, 'world', 0, $district)['status']);
    if ($selected_stairs) {
      $this->assertSame('ready', $queue->status($campaign, 'world', -1, $district)['status']);
      $this->assertSame(2, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    }
    $first = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_payload'])->execute()->fetchField();
    $proposal = json_decode($first, TRUE, 512, JSON_THROW_ON_ERROR)['proposal'];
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
    (new \ReflectionProperty(CampaignCharacterRuntimeResolverService::class, 'forestCaveDistrictQueue'))->setValue($resolver, NULL);
    $entry_method = new \ReflectionMethod(CampaignCharacterRuntimeResolverService::class, 'recordConfirmedPlayerEntry');
    $pc_record = $placed + ['instance_id' => 'pc-test', 'name' => 'Original player', 'state_data' => '{}'];
    $entry_method->invoke($resolver, $campaign, $pc_record);
    $entry_method->invoke($resolver, $campaign, $pc_record);
    $this->assertSame(0, (int) $db->select('dc_campaign_actor_runtime_state')
      ->condition('actor_instance_id', 'pc-test')->countQuery()->execute()->fetchField(),
      'Confirmed PC entry must not write the retired actor runtime state table.');
    $queue->confirmedPlayerMovement($campaign, 'world', 0, [$proposal['entrance_cell']]);
    $neighbors = array_values(array_filter(array_slice($items, 1), static fn(array $item): bool =>
      !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $item['request']['district_h3'], 0)
      && !ForestCaveDistrictPlanner::proposesDownward('1', 'world', $item['request']['district_h3'], 1)
    ));
    $this->assertNotEmpty($neighbors);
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
      $row = $db->select('dc_campaign_maps', 'm')->fields('m', ['source_dungeon_id'])->condition('dungeon_id', $neighbor_id)->execute()->fetchField();
      $json = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_payload'])->condition('source_id', $row)->execute()->fetchField();
      $target_proposal = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR)['proposal'];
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
      $movement = new NativeHexMovementService($db, $positions, $native_scopes, new MovementResolverService(new HexUtilityService()), new ConnectorDefinitionService($db));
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
    $population = $this->createMock(ForestCavePopulationInterface::class);
    $population->expects($this->once())->method('populate')->with(
      $this->anything(), $this->isType('string'),
      $this->callback(static fn(array $proposal): bool => $proposal['profile'] === 'forest' && $proposal['protected_cells'] !== []),
    );
    $service = new ForestCaveDistrictProvisioner($db, $copies, $population);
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
    $this->assertSame(1, (int) $db->select('dc_forest_cave_district_sources')->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertCount(2401, $db->select('dungeoncrawler_content_h3_room_cells')->fields('dungeoncrawler_content_h3_room_cells', ['h3_index'])->execute()->fetchCol());
    $row = $db->select('dc_campaign_districts', 'd')->fields('d')->execute()->fetchAssoc();
    $this->assertNotSame('', $row['description']);
    $layout = json_decode($row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $objects = array_filter($layout['hexes'], static fn(array $hex): bool => !empty($hex['objects']));
    $this->assertNotEmpty($objects);
    $this->assertNotSame('', reset($objects)['objects'][0]['description']);
  }

  public function testUntraversableStoredSourceIsRejectedBeforePackageOrCopy(): void {
    $db = $this->database();
    $copies = $this->copies($db);
    $service = new ForestCaveDistrictProvisioner($db, $copies);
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
    $stored = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_id', 'source_payload'])->execute()->fetchAssoc();
    $snapshot = json_decode((string) $stored['source_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    // Turn the entire compiled surface into wall: the ground has no
    // passable terrain and no passable entry/start cell.
    foreach ($snapshot['canonical']['aggregate']['metadata']['compiled_surface']['hexes'] as &$hex) {
      if (isset($hex['terrain_type'])) {
        $hex['terrain_type'] = 'wall';
      }
      if (isset($hex['passable'])) {
        $hex['passable'] = FALSE;
      }
    }
    unset($hex);
    $encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $db->update('dc_forest_cave_district_sources')
      ->fields(['source_payload' => $encoded, 'payload_hash' => hash('sha256', $encoded)])
      ->condition('source_id', $stored['source_id'])
      ->execute();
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
    $service = new ForestCaveDistrictProvisioner($db, $this->copies($db));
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
    $snapshots = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_payload'])->execute()->fetchCol();
    $proposals = array_map(static fn(string $json): array => json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR)['proposal'], $snapshots);
    $this->assertSame('cave', $proposals[0]['profile']);
    $this->assertNotEmpty(array_filter($proposals[0]['cells'], static fn(array $cell): bool => $cell['role'] === 'wall' && !$cell['passable']));
    $target = array_fill_keys($proposals[1]['transition_cells'], TRUE);
    $linked = FALSE;
    $border_a = $border_b = '';
    foreach ($proposals[0]['transition_cells'] as $cell) {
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
    $population = $this->createMock(ForestCavePopulationInterface::class);
    $population->expects($this->exactly(2))->method('populate');
    $authority = new ConnectorDefinitionService($db);
    $service = new ForestCaveDistrictProvisioner($db, $this->copies($db), $population, $authority);
    $queue = new ForestCaveDistrictQueue($db, $factory, $lock, $service);
    $queue->provisionInitial($campaign, 'world', $district, 'seed', 1, ForestCaveDistrictQueue::POPULATION_RULE);
    $upper = $queue->status($campaign, 'world', 0, $district);
    $lower = $queue->status($campaign, 'world', -1, $district);
    $this->assertSame('ready', $upper['status']);
    $this->assertSame('ready', $lower['status']);
    $this->assertSame(2, (int) $db->select('dc_campaign_maps')->countQuery()->execute()->fetchField());
    $this->assertSame(2, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    $sources = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_payload'])->execute()->fetchCol();
    $snapshots = array_map(static fn(string $json): array => json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR), $sources);
    usort($snapshots, static fn(array $a, array $b): int => $b['request']['level_id'] <=> $a['request']['level_id']);
    $path = $snapshots[0]['proposal']['stairs']['down'];
    $this->assertSame($path, $snapshots[1]['proposal']['stairs']['up']);
    foreach ($snapshots as $snapshot) {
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
      foreach ($path as $cell) {
        $this->assertArrayHasKey($cell, $seen, 'Every stair cell must be physically reachable.');
        $this->assertContains($cell, $proposal['protected_cells']);
      }
    }
    $down = $authority->resolveCampaignLevelTransition($campaign, 'world', 0, -1, $path[2], [$upper['runtime_district_id']], [$lower['runtime_district_id']]);
    $up = $authority->resolveCampaignLevelTransition($campaign, 'world', -1, 0, $path[2], [$lower['runtime_district_id']], [$upper['runtime_district_id']]);
    $this->assertSame($lower['runtime_district_id'], $down['dungeon_id']);
    $this->assertSame($upper['runtime_district_id'], $up['dungeon_id']);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, is_active INTEGER)');
    $upper_hexes = array_column($snapshots[0]['canonical']['aggregate']['metadata']['compiled_surface']['hexes'], NULL, 'h3_index_res14');
    $origin = $upper_hexes[$path[1]];
    $target = $upper_hexes[$path[2]];
    $offset = H3SpatialHelper::h3CellOffset($path[1], $path[2]);
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn([
      'world_id' => 'world', 'level_id' => 0, 'dungeon_ids' => [$upper['runtime_district_id']],
      'adjacent_dungeon_ids' => [-1 => [$lower['runtime_district_id']]], 'display_resolution' => 14,
      'room_dungeons' => [$upper['runtime_district_id'] => $upper['runtime_district_id']],
      'cells_by_room' => [$upper['runtime_district_id'] => [
        $path[1] => implode(':', [$origin['q'], $origin['r'], 0, 0]),
        $path[2] => implode(':', [$target['q'], $target['r'], $offset['q'], $offset['r']]),
      ]],
    ]);
    $native_movement = new NativeHexMovementService(
      $db, new NativeRoomPositionResolver($db), $scopes, new MovementResolverService(new HexUtilityService()), $authority,
    );
    $planned = $native_movement->planMove($campaign, 'hero', $path[2], 25, [
      'id' => 999, 'instance_id' => 'hero', 'h3_index' => $path[1], 'dungeon_id' => $upper['runtime_district_id'],
      'world_id' => 'world', 'level_id' => 0, 'level_q' => $origin['q'], 'level_r' => $origin['r'],
    ]);
    $this->assertArrayNotHasKey('error', $planned);
    $this->assertSame($lower['runtime_district_id'], $planned['destination']['dungeon_id']);
    $this->assertSame(-1, $planned['destination']['level_id']);
    $transaction = $db->startTransaction();
    $ids = $authority->saveCampaignCanonicalPairedStairs($campaign, $upper['runtime_district_id'], $lower['runtime_district_id']);
    unset($transaction);
    $this->assertCount(2, $ids);
    $this->assertSame(2, (int) $db->select('dc_campaign_connections')->countQuery()->execute()->fetchField());
    $db->update('dc_campaign_connections')->fields(['world_id' => 'conflict'])->condition('connection_id', $ids[1])->execute();
    $transaction = $db->startTransaction();
    try {
      $authority->saveCampaignCanonicalPairedStairs($campaign, $upper['runtime_district_id'], $lower['runtime_district_id']);
      $this->fail('A conflicting retry must not overwrite an existing connector.');
    }
    catch (\RuntimeException $exception) {
      $transaction->rollBack();
      $this->assertSame('campaign_canonical_stairs_connector_conflict', $exception->getMessage());
    }
    $db->update('dc_campaign_connections')->fields(['world_id' => 'world'])->condition('connection_id', $ids[1])->execute();
    $movement = new NativeHexMovementService(
      $db, new NativeRoomPositionResolver($db), $this->createMock(NativeH3ScopeService::class),
      new MovementResolverService(new HexUtilityService()), $authority,
    );
    $resolve = new \ReflectionMethod(NativeHexMovementService::class, 'resolveElevationLayerTransition');
    foreach ([[0, -1, $upper, $lower, 0], [-1, 0, $lower, $upper, 1]] as [$from_level, $to_level, $from, $to, $index]) {
      $hexes = array_column($snapshots[$index]['canonical']['aggregate']['metadata']['compiled_surface']['hexes'], NULL, 'h3_index_res14');
      $hex = $hexes[$path[2]];
      $move_scope = ['rooms' => ['room:' . $from['runtime_district_id'] => ['movement' => ['hex_lookup' => [$hex['q'] . ':' . $hex['r'] => $hex]]]]];
      $native_scope = ['world_id' => 'world', 'level_id' => $from_level, 'dungeon_ids' => [$from['runtime_district_id']], 'adjacent_dungeon_ids' => [$to_level => [$to['runtime_district_id']]]];
      $result = $resolve->invoke($movement, $campaign, $path[2], ['room_id' => $from['runtime_district_id'], 'local_hex' => ['q' => $hex['q'], 'r' => $hex['r']]], $move_scope, $native_scope);
      $this->assertSame($to['runtime_district_id'], $result['dungeon_id']);
      $this->assertSame($to_level, $result['level_id']);
    }
    $db->update('dc_campaign_connections')->fields(['state' => 'locked', 'is_passable' => 0])->condition('connection_id', $ids[1])->execute();
    $transaction = $db->startTransaction();
    $this->assertSame($ids, $authority->saveCampaignCanonicalPairedStairs($campaign, $upper['runtime_district_id'], $lower['runtime_district_id']));
    unset($transaction);
    $this->assertSame('locked', $db->select('dc_campaign_connections', 'c')->fields('c', ['state'])->condition('connection_id', $ids[1])->execute()->fetchField());
    $this->expectExceptionMessage('0 valid stair connectors');
    $resolve->invoke($movement, $campaign, $path[2], ['room_id' => $from['runtime_district_id'], 'local_hex' => ['q' => $hex['q'], 'r' => $hex['r']]], $move_scope, $native_scope);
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
    $population = $this->createMock(ForestCavePopulationInterface::class);
    $population->expects($this->exactly(3))->method('populate');
    $authority = new ConnectorDefinitionService($db);
    $service = new ForestCaveDistrictProvisioner($db, $this->copies($db), $population, $authority);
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
    $sources = $db->select('dc_forest_cave_district_sources', 's')->fields('s', ['source_payload'])->execute()->fetchCol();
    $by_level = [];
    foreach ($sources as $json) {
      $snapshot = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
      $by_level[(int) $snapshot['request']['level_id']] = $snapshot;
    }
    $this->assertSame('cave', $by_level[1]['proposal']['profile']);
    $this->assertSame('forest', $by_level[0]['proposal']['profile']);
    $this->assertSame('cave', $by_level[-1]['proposal']['profile']);
    $path_up = $by_level[1]['proposal']['stairs']['down'];
    $path_down = $by_level[0]['proposal']['stairs']['down'];
    $this->assertCount(5, $path_up);
    $this->assertCount(5, $path_down);
    $this->assertSame($path_up, $by_level[0]['proposal']['stairs']['up']);
    $this->assertSame($path_down, $by_level[-1]['proposal']['stairs']['up']);
    $this->assertNotSame($path_up, $path_down);
    $this->assertSame([], $by_level[1]['proposal']['stairs']['up'] ?? []);
    $this->assertSame([], $by_level[-1]['proposal']['stairs']['down'] ?? []);
    $cases = [
      [1, 'down', 0],
      [0, 'down', 0],
      [0, 'up', 20],
      [-1, 'up', 20],
    ];
    foreach ($cases as [$level, $direction, $base]) {
      $hexes = array_column($by_level[$level]['canonical']['aggregate']['metadata']['compiled_surface']['hexes'], NULL, 'h3_index_res14');
      foreach ($by_level[$level]['proposal']['stairs'][$direction] as $step => $cell) {
        $hex = $hexes[$cell];
        $this->assertSame('stairs', $hex['terrain_type']);
        $this->assertTrue($hex['passable']);
        $this->assertSame($base - 5 * $step, $hex['elevation_ft']);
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
        $campaign, 'world', $from_level, $to_level, $path[2],
        [$from['runtime_district_id']], [$to['runtime_district_id']],
      );
      $this->assertSame($to['runtime_district_id'], $result['dungeon_id']);
      $this->assertSame($expected_level, $result['level_id']);
    }
    foreach ($transitions as [$from_level, $to_level, $from, $to]) {
      $this->assertSame(1, (int) $db->select('dc_campaign_connections', 'c')
        ->condition('campaign_id', $campaign)->condition('world_id', 'world')
        ->condition('kind', 'stairs')->condition('from_level_id', $from_level)->condition('to_level_id', $to_level)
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
      $db, new NativeRoomPositionResolver($db), $scopes, new MovementResolverService(new HexUtilityService()), $authority,
    );
    $planned = $native_movement->planMove($campaign, 'hero', $path_up[2], 25, [
      'id' => 999, 'instance_id' => 'hero', 'h3_index' => $path_up[1], 'dungeon_id' => $forest['runtime_district_id'],
      'world_id' => 'world', 'level_id' => 0, 'level_q' => $origin['q'], 'level_r' => $origin['r'],
    ]);
    $this->assertArrayNotHasKey('error', $planned);
    $this->assertSame($upper['runtime_district_id'], $planned['destination']['dungeon_id']);
    $this->assertSame(1, $planned['destination']['level_id']);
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
    $service = new ForestCaveDistrictProvisioner($db, $this->copies($db), $this->createMock(ForestCavePopulationInterface::class), $authority);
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
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, campaign_id INTEGER, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER, publication_status TEXT, published_version_id TEXT, created INTEGER, updated INTEGER)');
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

}
