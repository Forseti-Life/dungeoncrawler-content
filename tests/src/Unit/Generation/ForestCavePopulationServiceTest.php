<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignMembershipService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Generation\ActorCandidateResolver;
use Drupal\dungeoncrawler_content\Service\Generation\ActorInstantiationService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCavePopulationService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

final class ForestCavePopulationServiceTest extends UnitTestCase {

  public function testActorAuthorityPersistsSnapshotAndIsIdempotent(): void {
    [$db, $service, $request, $proposal, $definition] = $this->fixture();
    $transaction = $db->startTransaction();
    $service->populate($request, 'runtime', $proposal);
    unset($transaction);
    $row = $db->select('dc_forest_cave_population', 'p')->fields('p')->execute()->fetchAssoc();
    $snapshot = json_decode($row['population_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(hash('sha256', $row['population_payload']), $row['payload_hash']);
    $this->assertSame($snapshot['target']['actor_count'], $snapshot['population']['actor_count']);
    $this->assertSame(0, $snapshot['metrics']['model_calls']);
    $this->assertSame(0, $snapshot['metrics']['runtime_only_count']);
    $this->assertSame($definition['actor_id'], $snapshot['candidate_receipt']['candidates'][0]['actor_id']);
    $this->assertGreaterThanOrEqual(0.75, $snapshot['target']['secondary_multiplier']);
    $this->assertLessThanOrEqual(5, $snapshot['target']['secondary_multiplier']);
    $actors = $db->select('dc_campaign_characters', 'c')->fields('c')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount($snapshot['target']['actor_count'], $actors);
    $this->assertSame(0, (int) $db->select('dc_campaign_actor_runtime_state')->countQuery()->execute()->fetchField());
    foreach ($actors as $actor) {
      $state = json_decode($actor['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('creature', $state['source_canonical_actor_id']);
      $this->assertContains($actor['instance_id'], array_column($snapshot['population']['placements'], 'instance_id'));
      $this->assertSame('world', $actor['position_world_id']);
      $this->assertNotContains($actor['position_h3'], $proposal['protected_cells']);
      $this->assertSame('npc', $actor['type']);
    }
    $db->update('dc_campaign_characters')->fields(['position_h3' => 'moved'])->condition('id', $actors[0]['id'])->execute();
    $transaction = $db->startTransaction();
    $service->populate($request, 'runtime', $proposal);
    unset($transaction);
    $this->assertSame($snapshot['target']['actor_count'], (int) $db->select('dc_campaign_characters')->countQuery()->execute()->fetchField());
    $this->assertSame('moved', $db->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])->condition('id', $actors[0]['id'])->execute()->fetchField());
    $this->assertSame($row['population_payload'], $db->select('dc_forest_cave_population', 'p')->fields('p', ['population_payload'])->execute()->fetchField());
  }

  public function testActorFailureRollsBackActorsAndSnapshot(): void {
    [$db, $service, $request, $proposal] = $this->fixture();
    $db->getClientConnection()->exec("CREATE TRIGGER reject_second_actor BEFORE INSERT ON dc_campaign_characters WHEN (SELECT COUNT(*) FROM dc_campaign_characters) >= 1 BEGIN SELECT RAISE(ABORT, 'actor rejected'); END");
    $transaction = $db->startTransaction();
    try {
      $service->populate($request, 'runtime', $proposal);
      $this->fail('The actor authority failure must propagate.');
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      $this->assertStringContainsString('actor rejected', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_forest_cave_population')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_campaign_actor_runtime_state')->countQuery()->execute()->fetchField());
  }

  public function testCanonicalCoverageMissWarnsAndPersistsEmptyPopulation(): void {
    [$db, $service, $request, $proposal] = $this->fixture(FALSE);
    $transaction = $db->startTransaction();
    $service->populate($request, 'runtime', $proposal);
    unset($transaction);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters')->countQuery()->execute()->fetchField());
    $row = $db->select('dc_forest_cave_population', 'p')->fields('p')->execute()->fetchAssoc();
    $snapshot = json_decode((string) $row['population_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(0, $snapshot['population']['actor_count']);
    $this->assertSame([], $snapshot['population']['placements']);
    $this->assertSame('canonical_coverage_missing:forest:3', $snapshot['warnings'][0]['code']);
    $this->assertSame(1, $snapshot['metrics']['coverage_warning_count']);
  }

  public function testOccupiedCellsAndCorruptSnapshotsAreRejected(): void {
    [$db, $service, $request, $proposal] = $this->fixture();
    $available = array_values(array_filter($proposal['cells'], static fn(array $cell): bool =>
      $cell['passable'] && !in_array($cell['h3_index'], $proposal['protected_cells'], TRUE)
    ));
    $occupied = $available[0]['h3_index'];
    $db->insert('dc_campaign_characters')->fields([
      'id' => 999, 'campaign_id' => 1, 'instance_id' => 'existing', 'type' => 'pc',
      'position_h3' => $occupied, 'position_world_id' => 'world', 'position_level_id' => 0,
    ])->execute();
    $transaction = $db->startTransaction();
    $service->populate($request, 'runtime', $proposal);
    unset($transaction);
    $json = $db->select('dc_forest_cave_population', 'p')->fields('p', ['population_payload'])->execute()->fetchField();
    $snapshot = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertNotContains($occupied, array_column($snapshot['population']['placements'], 'h3_index'));
    $db->update('dc_forest_cave_population')->fields(['population_payload' => '{}'])->execute();
    $transaction = $db->startTransaction();
    try {
      $service->populate($request, 'runtime', $proposal);
      $this->fail('A corrupt snapshot must not be reused.');
    }
    catch (\RuntimeException $exception) {
      $transaction->rollBack();
      $this->assertSame('forest_cave_population_snapshot_integrity_invalid', $exception->getMessage());
    }
  }

  private function fixture(bool $has_canonical_coverage = TRUE): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY, uid INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $db->query('CREATE TABLE {dc_forest_cave_population} (campaign_id INTEGER, runtime_district_id TEXT, population_payload TEXT, payload_hash TEXT, created INTEGER, PRIMARY KEY (campaign_id, runtime_district_id))');
    $db->query('CREATE TABLE {dc_campaign_actor_runtime_state} (campaign_id INTEGER, actor_instance_id TEXT, entity_type TEXT, character_id INTEGER, room_id TEXT, entity_payload TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, actor_instance_id))');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, cell_role TEXT, h3_index TEXT, source_q INTEGER DEFAULT 0, source_r INTEGER DEFAULT 0)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, uid INTEGER, character_id INTEGER, instance_id TEXT, campaign_id INTEGER, type TEXT, role TEXT, name TEXT, level INTEGER, ancestry TEXT, class TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, experience_points INTEGER, portrait TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, character_data TEXT, state_data TEXT, status INTEGER, lifecycle_state TEXT, is_active INTEGER, joined INTEGER, updated INTEGER, created INTEGER, changed INTEGER)');
    $db->insert('dc_campaigns')->fields(['id' => 1, 'uid' => 7])->execute();
    $db->insert('dc_campaign_maps')->fields(['campaign_id' => 1, 'dungeon_id' => 'runtime', 'world_id' => 'world', 'level_id' => 0])->execute();
    $anchor = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $proposal = ForestCaveDistrictPlanner::plan(H3SpatialHelper::h3GridDisk($anchor, 5), $anchor, [], 'layout', 0);
    foreach ($proposal['cells'] as $cell) {
      $db->insert('dungeoncrawler_content_h3_room_cells')->fields(['dungeon_id' => 'runtime', 'room_id' => 'runtime', 'h3_resolution' => 14, 'cell_role' => 'room_hex', 'h3_index' => $cell['h3_index']])->execute();
    }
    $request = ['campaign_id' => 1, 'world_id' => 'world', 'level_id' => 0, 'district_h3' => H3SpatialHelper::h3CellParent($anchor, 10), 'seed' => 'seed', 'party_level' => 3, 'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE];
    $definition = [
      'actor_id' => 'creature', 'version' => '1.0.0', 'display_name' => 'Forest creature', 'actor_type' => 'npc',
      'state_data' => ['name' => 'Forest creature', 'class' => 'creature', 'level' => 3, 'rarity' => 'common', 'traits' => ['forest'], 'portrait' => '/canonical/forest-creature.png', 'hex_footprint' => 1, 'description' => 'An original creature.', 'hp_current' => 12, 'max_hp' => 12, 'ac' => 16, 'spawn' => ['encounter_themes' => ['forest']]],
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')->willReturn($has_canonical_coverage ? [[
      'family' => 'actor',
      'definition_id' => 'creature',
      'version' => '1.0.0',
      'label' => 'Forest creature',
      'level' => 3,
      'rarity' => 'common',
      'tags' => ['forest'],
      'payload' => $definition,
    ]] : []);
    $definitions->method('requireCanonicalDefinitionRef')->willReturn([
      'definition_id' => 'creature',
      'version' => '1.0.0',
    ]);
    $definitions->method('definitionPayload')->willReturn($definition);
    $membership = $this->createMock(CampaignMembershipService::class);
    $membership->method('isMember')->willReturn(TRUE);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(UuidInterface::class);
    $i = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$i): string { return 'uuid-' . ++$i; });
    $authority = new ActorCommandProcessor($db, new DefinitionSchemaValidator(), $this->createMock(ActorDocumentConverter::class), $this->createMock(StateValidationService::class), $time, $uuid, new CampaignAuthorizationService($db, $membership));
    $service = new ForestCavePopulationService(
      $db,
      new ActorCandidateResolver($definitions),
      new ActorInstantiationService($db, $definitions, $authority),
    );
    return [$db, $service, $request, $proposal, $definition];
  }

}
