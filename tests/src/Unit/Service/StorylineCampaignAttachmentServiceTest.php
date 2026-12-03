<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\ActorNarrativeContextService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\ExitConnectorAuthorityService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineCampaignAttachmentService;
use Drupal\dungeoncrawler_content\Service\StorylineInstitutionRealizationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class StorylineCampaignAttachmentServiceTest extends UnitTestCase {

  public function testDependencyCannotBeAttachedAsAStandaloneStoryline(): void {
    [$service] = $this->createService([], ['valid' => TRUE, 'errors' => []], [
      'storyline_dependencies' => [['template_id' => 'owner', 'publication_id' => str_repeat('a', 64)]],
    ]);
    $this->expectExceptionMessage('storyline_dependency_composition_not_ready:story');
    $service->plan(1, 'story');
  }

  public function testCampaignSourceIgnoresNewerEditorDrafts(): void {
    [$service, $db, , $resolver] = $this->createService();
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeons} VALUES ('original-site', 'published-v2', 'published')");
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (dungeon_id TEXT, draft_id TEXT, updated_at INTEGER, status TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeon_editor_drafts} VALUES ('original-site', 'newer-draft', 999, 'active')");
    $published = ['source' => ['version_id' => 'published-v2']];
    $resolver->expects($this->once())->method('resolvePublishedDungeonSource')
      ->with(['dungeon_id' => 'original-site', 'version_id' => 'published-v2'])->willReturn($published);
    $result = (new \ReflectionMethod($service, 'loadCurrentPublishedDungeon'))->invoke($service, 'original-site');
    $this->assertSame($published, $result);
  }

  public function testDraftOnlyDungeonCannotBecomeACampaignSource(): void {
    [$service, $db, , $resolver] = $this->createService();
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeons} VALUES ('original-site', NULL, 'unpublished')");
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (dungeon_id TEXT, draft_id TEXT, status TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeon_editor_drafts} VALUES ('original-site', 'only-draft', 'active')");
    $resolver->expects($this->never())->method('resolvePublishedDungeonSource');
    $this->assertNull((new \ReflectionMethod($service, 'loadCurrentPublishedDungeon'))->invoke($service, 'original-site'));
  }

  public function testActorAndRelationshipChangesInvalidateThePreview(): void {
    [$service, $database] = $this->createService();
    $first = $service->plan(1, 'story');
    $this->assertSame('deliver_actor_private_report', $first['operations'][0]['operation']);
    $this->assertStringNotContainsString('Private clue', json_encode($first, JSON_THROW_ON_ERROR));
    $database->update('dc_campaign_characters')->fields(['hp_current' => 3])->condition('id', 1)->execute();
    $second = $service->plan(1, 'story');
    $this->assertNotSame($first['plan_id'], $second['plan_id']);
    $database->update('dc_campaign_relationships')->fields(['attitude' => 'hostile'])->condition('id', 1)->execute();
    $third = $service->plan(1, 'story');
    $this->assertNotSame($second['plan_id'], $third['plan_id']);
    $database->insert('dc_actor_received_information')->fields([
      'event_id' => 'receipt-1', 'campaign_id' => 1, 'content' => 'Already received',
    ])->execute();
    $fourth = $service->plan(1, 'story');
    $this->assertNotSame($third['plan_id'], $fourth['plan_id']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('storyline_attachment_plan_stale');
    $service->apply(1, 'story', $first['plan_id']);
  }

  public function testRetryOfOriginalPlanReturnsExistingAttachment(): void {
    [$service, $database, $manager] = $this->createService();
    $plan = $service->plan(1, 'story');
    $database->insert('dc_campaign_storylines')->fields([
      'id' => 1, 'campaign_id' => 1, 'storyline_id' => 'instance', 'template_id' => 'story',
      'template_version' => '1.0.0', 'contract_hash' => 'hash', 'status' => 'active', 'is_primary' => 0, 'updated_at' => 1,
    ])->execute();
    $manager->method('getCampaignStoryline')->willReturn([
      'storyline_id' => 'instance',
      'storyline_data' => ['metadata' => ['campaign_attachment' => ['plan_id' => $plan['plan_id']]]],
    ]);

    $result = $service->apply(1, 'story', $plan['plan_id']);
    $this->assertTrue($result['idempotent']);
    $this->assertFalse($result['applied']);
    $this->assertSame('instance', $result['storyline']['storyline_id']);
  }

  public function testPreviewRejectsInvalidActorMappingsAndPlayerCharacterCollisions(): void {
    [$service, $database] = $this->createService([
      'actors' => [['entity_ref' => 'npc_guide', 'runtime_instance_id' => 'npc_guide']],
    ]);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 1, 'type' => 'pc', 'instance_id' => 'player',
      'state_data' => '{}', 'updated' => 1, 'hp_current' => 5,
    ])->execute();
    foreach ([
      ['action' => 'map', 'runtime_instance_id' => 'player'],
      ['action' => 'clone', 'runtime_instance_id' => 'player'],
      ['action' => 'map', 'runtime_instance_id' => 'missing'],
    ] as $mapping) {
      $plan = $service->plan(1, 'story', ['actors' => ['npc_guide' => $mapping]]);
      $this->assertContains('campaign_actor_mapping_invalid', array_column($plan['findings'], 'code'));
    }
    $plan = $service->plan(1, 'story', ['actors' => ['npc_guide' => [
      'action' => 'map', 'runtime_instance_id' => 'npc_guide',
    ]]]);
    $this->assertNotContains('campaign_actor_mapping_invalid', array_column($plan['findings'], 'code'));
    $this->assertNotContains('player', array_column($plan['campaign_options']['actors'], 'runtime_instance_id'));
    $database->update('dc_campaign_characters')->fields(['type' => 'pc'])->condition('id', 1)->execute();
    $plan = $service->plan(1, 'story');
    $this->assertContains('campaign_actor_mapping_required', array_column($plan['findings'], 'code'));
  }

  public function testInvalidStorylineDefinitionBlocksPreview(): void {
    [$service] = $this->createService([], ['valid' => FALSE, 'errors' => ['Invalid objective.']]);
    $plan = $service->plan(1, 'story');
    $this->assertContains('storyline_definition_invalid', array_column($plan['findings'], 'code'));
    $this->assertFalse($plan['can_apply']);
  }

  public function testExistingRoomExitIsNotOfferedAsNewGateway(): void {
    [$service, $database] = $this->createService();
    $database->insert('dc_campaign_dungeons')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'dungeon', 'source_dungeon_id' => 'dungeon',
      'dungeon_data' => json_encode(['rooms' => [['room_id' => 'gateway']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_rooms')->fields([
      'id' => 1, 'campaign_id' => 1, 'room_id' => 'gateway', 'name' => 'Gateway', 'source_room_id' => 'gateway',
      'environment_tags' => '[]', 'updated' => 1,
      'layout_data' => json_encode([
        'hexes' => [['q' => 0, 'r' => 0, 'h3_index' => 'existing'], ['q' => 1, 'r' => 0, 'h3_index' => 'free']],
        'exit_points' => [['q' => 0, 'r' => 0, 'target_room_id' => 'other']],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $plan = $service->plan(1, 'story');
    $ports = $plan['campaign_options']['gateway_rooms'][0]['ports'];
    $this->assertNotContains('exit:0', array_column($ports, 'port_id'));
    $this->assertContains('boundary:1:0', array_column($ports, 'port_id'));
    $database->update('dc_campaign_rooms')
      ->fields(['environment_tags' => '["changed"]'])
      ->condition('room_id', 'gateway')->execute();
    $this->assertNotSame($plan['plan_id'], $service->plan(1, 'story')['plan_id']);
  }

  public function testApplyDeliversInformationAndPreservesExistingActor(): void {
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide');
    $previous_container = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
      $before = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
      $result = $service->apply(1, 'story', $plan['plan_id'], $decisions);
      $this->assertTrue($result['applied']);
      $this->assertSame($before, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
      $report = $database->select('dc_actor_received_information', 'i')->fields('i')->execute()->fetchAssoc();
      $this->assertSame('Private clue', $report['content']);
      $this->assertSame('actor_private', $report['visibility']);
      $this->assertSame(1, (int) $report['campaign_character_id']);
    }
    finally {
      $previous_container ? \Drupal::setContainer($previous_container) : \Drupal::unsetContainer();
    }
  }

  public function testFailedInformationDeliveryRollsBackAttachment(): void {
    [$service, $database, $decisions] = $this->configureApplyFixture('missing');
    $previous_container = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $before = $database->select('dc_campaign_rooms', 'r')->fields('r')->condition('room_id', 'gateway')->execute()->fetchAssoc();
      try {
        $service->apply(1, 'story', $plan['plan_id'], $decisions);
        $this->fail('Missing report recipient should reject attachment.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('was not realized', $exception->getMessage());
      }
      $this->assertSame(0, (int) $database->select('dc_campaign_storylines', 's')->countQuery()->execute()->fetchField());
      $this->assertSame($before, $database->select('dc_campaign_rooms', 'r')->fields('r')->condition('room_id', 'gateway')->execute()->fetchAssoc());
    }
    finally {
      $previous_container ? \Drupal::setContainer($previous_container) : \Drupal::unsetContainer();
    }
  }

  public function testPreviewRejectsUnavailableRoomSnapshotAndExistingPlacement(): void {
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide');
    $database->delete('dc_campaign_dungeons')->condition('dungeon_id', 'story-instance')->execute();
    $plan = $service->plan(1, 'story', $decisions);
    $codes = array_column($plan['findings'], 'code');
    $this->assertContains('published_room_definition_snapshot_unavailable', $codes, json_encode($plan['findings'], JSON_THROW_ON_ERROR));
    $this->assertContains('campaign_room_placement_already_exists', $codes);
    $this->assertFalse($plan['can_apply']);
  }

  private function installApplyContainer(Connection $database): ?\Psr\Container\ContainerInterface {
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_narrative_context_service', new ActorNarrativeContextService($database));
    $state = $this->createMock(CampaignStateService::class);
    $state->method('getState')->willReturn(['state' => []]);
    $container->set('dungeoncrawler_content.campaign_state_service', $state);
    \Drupal::setContainer($container);
    return $previous;
  }

  private function configureApplyFixture(string $recipient): array {
    $manifest = [
      'dungeons' => [['dungeon_id' => 'story-dungeon']],
      'rooms' => [['room_id' => 'story-room', 'dungeon_id' => 'story-dungeon']],
      'entry_point' => ['dungeon_id' => 'story-dungeon', 'room_id' => 'story-room'],
    ];
    [$service, $db, $manager, $resolver, $connector] = $this->createService($manifest);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (room_id TEXT, version_id TEXT, version TEXT, payload_hash TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeons} VALUES ('story-dungeon', 'version-1', 'published')");
    $db->query("INSERT INTO {dungeoncrawler_content_rooms} VALUES ('story-room', 'room-version-1', 'published')");
    $db->query("INSERT INTO {dungeoncrawler_content_room_versions} VALUES ('story-room', 'room-version-1', '1', 'hash')");
    $resolver->method('resolvePublishedDungeonSource')->willReturn([
      'source' => ['version_id' => 'version-1'],
      'version_row' => ['payload_hash' => 'hash'],
      'aggregate' => ['room_placements' => [[
        'room_id' => 'story-room', 'placement_id' => 'story-placement', 'version_id' => 'room-version-1',
      ]]],
      'room_versions_by_placement' => ['story-placement' => [
        'row' => ['version_id' => 'room-version-1'],
        'room' => ['room_id' => 'story-room', 'placements' => [[
          'instance_id' => 'item-placement',
          'definition_ref' => ['family' => 'item', 'definition_id' => 'item', 'version' => '1'],
        ]]],
      ]],
    ]);
    $db->insert('dc_campaign_dungeons')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'existing', 'source_dungeon_id' => 'existing',
      'dungeon_data' => json_encode(['rooms' => [['room_id' => 'gateway']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $db->insert('dc_campaign_dungeons')->fields([
      'id' => 2, 'campaign_id' => 1, 'dungeon_id' => 'story-instance', 'source_dungeon_id' => 'story-dungeon',
      'dungeon_data' => json_encode(['metadata' => ['source_version_id' => 'version-1'], 'rooms' => [['room_id' => 'story-placement']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    foreach (['gateway' => 'gateway', 'story-placement' => 'story-room'] as $room_id => $source_id) {
      $db->insert('dc_campaign_rooms')->fields([
        'campaign_id' => 1, 'room_id' => $room_id, 'name' => $room_id, 'source_room_id' => $source_id,
        'environment_tags' => '[]', 'updated' => 1,
        'layout_data' => json_encode([
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index' => 'test-h3']],
          'entry_points' => [['q' => 0, 'r' => 0]], 'exit_points' => [['q' => 0, 'r' => 0]],
        ], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $connector->method('saveCampaignConnector')->willReturn('connector');
    $storyline = [
      'storyline_id' => 'instance', 'template_id' => 'story', 'template_version' => '1.0.0',
      'storyline_data' => ['contacts' => [[
        'entity_id' => 'npc_guide', 'contact_id' => 'guide', 'runtime_entity_id' => $recipient,
        'relationship_state' => ['authored_details' => ['knowledge' => 'Private clue']],
      ]]],
    ];
    $manager->method('instantiateStorylineTemplate')->willReturnCallback(static function () use ($db, &$storyline): array {
      $db->insert('dc_campaign_storylines')->fields([
        'id' => 1, 'campaign_id' => 1, 'storyline_id' => 'instance', 'template_id' => 'story',
        'template_version' => '1.0.0', 'contract_hash' => 'hash', 'status' => 'available', 'is_primary' => 0, 'updated_at' => 1,
      ])->execute();
      return $storyline;
    });
    $manager->method('recordCampaignAttachment')->willReturnCallback(static function ($campaign, $id, $attachment) use (&$storyline): array {
      $storyline['storyline_data']['metadata']['campaign_attachment'] = $attachment;
      return $storyline;
    });
    $manager->method('activateCampaignStoryline')->willReturnCallback(static function () use (&$storyline): array {
      return $storyline;
    });
    return [$service, $db, ['campaign_gateway_room_id' => 'gateway', 'travel_distance' => 1]];
  }

  private function createService(array $manifest = [], array $validation = ['valid' => TRUE, 'errors' => []], array $metadata = []): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    foreach ([
      'dc_campaigns' => 'id INTEGER PRIMARY KEY, campaign_data TEXT',
      'dc_campaign_characters' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, type TEXT, instance_id TEXT, state_data TEXT, updated INTEGER, hp_current INTEGER',
      'dc_campaign_relationships' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, attitude TEXT',
      'dc_campaign_subject_registry' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_campaign_storylines' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, storyline_id TEXT, template_id TEXT, template_version TEXT, contract_hash TEXT, status TEXT, is_primary INTEGER, updated_at INTEGER',
      'dc_campaign_dungeons' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, dungeon_data TEXT, updated INTEGER',
      'dc_campaign_rooms' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, room_id TEXT, name TEXT, source_room_id TEXT, environment_tags TEXT, layout_data TEXT, updated INTEGER',
      'dc_campaign_connections' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, updated INTEGER',
      'dc_campaign_content_registry' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, content_id TEXT, source_content_id TEXT, content_type TEXT, updated INTEGER',
      'dc_campaign_quests' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_campaign_quest_progress' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_stance_state' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_campaign_item_instances' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_actor_received_information' => 'event_id TEXT PRIMARY KEY, campaign_id INTEGER, campaign_character_id INTEGER, storyline_id TEXT, template_id TEXT, template_version TEXT, template_contract_hash TEXT, contact_id TEXT, delivery_type TEXT, visibility TEXT, status TEXT, world_time TEXT, content TEXT, created_at INTEGER',
    ] as $table => $fields) {
      $db->query("CREATE TABLE {{$table}} ($fields)");
    }
    $db->query("INSERT INTO {dc_campaigns} VALUES (1, '{}')");
    $db->query("INSERT INTO {dc_campaign_characters} VALUES (1, 1, 'npc', 'npc_guide', '{\"content_id\":\"npc_guide\"}', 1, 7)");
    $db->query("INSERT INTO {dc_campaign_relationships} VALUES (1, 1, 'friendly')");
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('prepareStorylineDefinition')->willReturn([]);
    $manager->method('validateNormalizedStorylineDefinition')->willReturn($validation);
    $manager->method('getTemplate')->willReturn([
      'version' => '1.0.0',
      'template_data' => ['metadata' => $metadata, 'contacts' => [[
        'entity_id' => 'npc_guide',
        'contact_id' => 'guide',
        'relationship_state' => ['authored_details' => ['knowledge' => 'Private clue']],
      ]]],
    ]);
    $realization = $this->createMock(StorylineRealizationService::class);
    $realization->method('describeStorylineAssets')->willReturn($manifest);
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $connector = $this->createMock(ExitConnectorAuthorityService::class);
    return [new StorylineCampaignAttachmentService(
      $db, $manager, $realization,
      $resolver,
      $this->createMock(CampaignInitializationService::class),
      $this->createMock(RelationshipManagerService::class),
      $connector,
      $this->createMock(StorylineInstitutionRealizationService::class),
    ), $db, $manager, $resolver, $connector];
  }

}
