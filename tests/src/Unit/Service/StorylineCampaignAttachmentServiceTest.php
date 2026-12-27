<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\ActorNarrativeContextService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\ExitConnectorAuthorityService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\CampaignItemDefinitionStorage;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineCampaignAttachmentService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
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

  public function testPreviewAcceptsActorsRegardlessOfTypeAndRejectsInvalidMappings(): void {
    [$service, $database] = $this->createService([
      'actors' => [['entity_ref' => 'npc_guide', 'runtime_instance_id' => 'npc_guide']],
    ]);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 1, 'type' => 'pc', 'instance_id' => 'player',
      'state_data' => '{}', 'updated' => 1, 'hp_current' => 5,
    ])->execute();
    foreach ([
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
    $this->assertContains('player', array_column($plan['campaign_options']['actors'], 'runtime_instance_id'));
    $plan = $service->plan(1, 'story', ['actors' => ['npc_guide' => [
      'action' => 'map', 'runtime_instance_id' => 'player',
    ]]]);
    $this->assertNotContains('campaign_actor_mapping_invalid', array_column($plan['findings'], 'code'));
    $database->update('dc_campaign_characters')->fields([
      'type' => 'pc', 'state_data' => '{"content_id":"npc_guide"}',
    ])->condition('id', 1)->execute();
    $plan = $service->plan(1, 'story');
    $this->assertContains('campaign_actor_exact_identity_reuse', array_column($plan['findings'], 'code'));
  }

  public function testPreviewReusesCampaignActorAcrossSourceVersions(): void {
    [$service, $database] = $this->createService([
      'actors' => [['entity_ref' => 'npc_guide', 'runtime_instance_id' => 'npc_guide']],
    ], ['valid' => TRUE, 'errors' => []], [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [['actor_id' => 'npc_guide', 'version' => '1.0.1']],
    ]);
    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"npc_guide","source_canonical_actor_id":"npc_guide","source_canonical_actor_version":"1.0.0"}',
    ])->condition('id', 1)->execute();
    $plan = $service->plan(1, 'story');
    $this->assertContains('campaign_actor_exact_identity_reuse', array_column($plan['findings'], 'code'));
    $plan = $service->plan(1, 'story', ['actors' => ['npc_guide' => [
      'action' => 'map', 'runtime_instance_id' => 'npc_guide',
    ]]]);
    $this->assertNotContains('campaign_actor_mapping_invalid', array_column($plan['findings'], 'code'));
    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"npc_guide","source_canonical_actor_id":"npc_guide","source_canonical_actor_version":"1.0.1"}',
    ])->condition('id', 1)->execute();
    $this->assertContains('campaign_actor_exact_identity_reuse', array_column($service->plan(1, 'story')['findings'], 'code'));
    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"npc_guide","source_canonical_actor_id":"different"}',
    ])->condition('id', 1)->execute();
    $this->assertContains('campaign_actor_mapping_required', array_column($service->plan(1, 'story')['findings'], 'code'));
  }

  public function testPreviewReusesActorByCanonicalSourceIdentity(): void {
    [$service, $database, , , , $realization] = $this->createService([
      'actors' => [['entity_ref' => 'guide', 'runtime_instance_id' => 'npc_guide']],
    ], ['valid' => TRUE, 'errors' => []], [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
    ]);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 1, 'type' => 'pc', 'instance_id' => 'pc-1-42',
      'state_data' => '{}', 'updated' => 1, 'hp_current' => 5,
    ])->execute();
    $realization->method('findCampaignActorBySource')->with(1, 'guide')
      ->willReturn(['instance_id' => 'pc-1-42']);
    $database->update('dc_campaign_characters')->fields(['instance_id' => 'other'])->condition('id', 1)->execute();
    $plan = $service->plan(1, 'story');
    $reuse = array_values(array_filter($plan['findings'], static fn(array $finding): bool => $finding['code'] === 'campaign_actor_exact_identity_reuse'));
    $this->assertCount(1, $reuse);
    $this->assertSame('pc-1-42', $reuse[0]['evidence']['runtime_instance_id']);
    $mapped = $service->plan(1, 'story', ['actors' => ['guide' => [
      'action' => 'map', 'runtime_instance_id' => 'pc-1-42',
    ]]]);
    $this->assertNotContains('campaign_actor_mapping_invalid', array_column($mapped['findings'], 'code'));
  }

  public function testPreviewRejectsConflictingDefaultAndSourceInstances(): void {
    [$service, $database, , , , $realization] = $this->createService([
      'actors' => [['entity_ref' => 'guide', 'runtime_instance_id' => 'npc_guide']],
    ]);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 1, 'type' => 'npc', 'instance_id' => 'placed-guide',
      'state_data' => '{}', 'updated' => 1, 'hp_current' => 5,
    ])->execute();
    $realization->method('findCampaignActorBySource')->with(1, 'guide')
      ->willReturn(['instance_id' => 'placed-guide']);
    $plan = $service->plan(1, 'story');
    $this->assertContains('campaign_actor_source_instance_ambiguous', array_column($plan['findings'], 'code'));
    $this->assertFalse($plan['can_apply']);
  }

  public function testPreviewRequiresMappingForDefaultExplicitClone(): void {
    [$service, $database] = $this->createService([
      'actors' => [['entity_ref' => 'npc_guide', 'runtime_instance_id' => 'npc_guide']],
    ]);
    $database->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"npc_guide","_campaign_identity":{"explicit_clone":true}}',
    ])->condition('id', 1)->execute();
    $plan = $service->plan(1, 'story');
    $this->assertContains('campaign_actor_mapping_required', array_column($plan['findings'], 'code'));
    $this->assertFalse($plan['can_apply']);
  }

  public function testInvalidStorylineDefinitionBlocksPreview(): void {
    [$service] = $this->createService([], ['valid' => FALSE, 'errors' => ['Invalid objective.']]);
    $plan = $service->plan(1, 'story');
    $this->assertContains('storyline_definition_invalid', array_column($plan['findings'], 'code'));
    $this->assertFalse($plan['can_apply']);
  }

  public function testPreviewReusesCampaignItemAcrossSourceVersions(): void {
    [$service, $database] = $this->createService(['items' => [['content_id' => 'lantern']]], ['valid' => TRUE, 'errors' => []], [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ]);
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'lantern',
      'source_content_id' => 'lantern', 'source_version' => '2.0.0', 'updated' => 1,
    ])->execute();
    $this->assertContains('campaign_item_exact_identity_reuse', array_column($service->plan(1, 'story')['findings'], 'code'));
    $database->update('dc_campaign_content_registry')->fields(['source_version' => '1.0.0'])->execute();
    $this->assertContains('campaign_item_exact_identity_reuse', array_column($service->plan(1, 'story')['findings'], 'code'));
    $database->update('dc_campaign_content_registry')->fields(['source_content_id' => 'other'])->execute();
    $this->assertContains('campaign_item_source_conflict', array_column($service->plan(1, 'story')['findings'], 'code'));
  }

  public function testExistingRoomExitIsNotOfferedAsNewGateway(): void {
    [$service, $database] = $this->createService();
    $database->insert('dc_campaign_maps')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'dungeon', 'source_dungeon_id' => 'dungeon',
      'dungeon_data' => json_encode(['rooms' => [['room_id' => 'gateway']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_districts')->fields([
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
    $database->update('dc_campaign_districts')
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

  public function testApplyPassesCampaignPrincipalToActorRealization(): void {
    $account = $this->createMock(AccountInterface::class);
    [$service, $database, $decisions, , $realization] = $this->configureApplyFixture('npc_guide', NULL, $account);
    $realization->expects($this->once())->method('realizeStorylineNpcs')
      ->with(
        1,
        $this->anything(),
        [],
        ['story-room' => 'story-placement'],
        NULL,
        $this->identicalTo($account),
      )
      ->willReturn([]);
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testAttachmentProjectsCapturedItemVersion(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern', 'version' => '1.0.0',
      'source_data' => '{"name":"Old lantern","level":1,"rarity":"common","tags":"[]","schema_data":"{\"description\":\"Original\"}"}',
    ])->execute();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
      $item = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
      $this->assertSame('lantern', $item['source_content_id']);
      $this->assertSame('1.0.0', $item['source_version']);
      $this->assertSame('Old lantern', $item['name']);
      $this->assertSame('{"description":"Original"}', $item['schema_data']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testAttachmentKeepsExistingCampaignItemFromAnotherSourceVersion(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'lantern',
      'source_content_id' => 'lantern', 'source_version' => '2.0.0',
      'name' => 'Campaign lantern', 'schema_data' => '{"description":"Campaign change"}',
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern',
      'version' => '1.0.0',
      'source_data' => '{"name":"Old lantern","level":1,"rarity":"common","tags":"[]","schema_data":"{\"description\":\"Original\"}"}',
    ])->execute();
    $before = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
      $this->assertSame($before, $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Legacy storylines use the current canonical item through the same writer.
   */
  public function testUnpinnedStorylineAddsCurrentItemAttributes(): void {
    [$service, $database, $decisions, , $realization] = $this->configureApplyFixture(
      'npc_guide', NULL, NULL, [], FALSE, [['asset_type' => 'item', 'asset_id' => 'lantern']]
    );
    $item = [
      'item_id' => 'lantern', 'name' => 'Lantern', 'item_type' => 'adventuring_gear',
      'level' => 1, 'rarity' => 'common', 'schema_version' => '1.0.0',
    ];
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1, 'content_type' => 'item', 'content_id' => 'lantern',
      'source_content_id' => 'lantern', 'source_version' => 'old',
      'name' => 'Lantern', 'tags' => '[]', 'schema_data' => json_encode($item, JSON_THROW_ON_ERROR),
    ])->execute();
    $database->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN state_data TEXT');
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 7, 'campaign_id' => 1, 'state_data' => '{"consumed":true}',
    ])->execute();
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'version' => 'current',
      'name' => 'Lantern', 'level' => 1, 'rarity' => 'common', 'tags' => '[]',
      'schema_data' => json_encode($item + ['bulk' => 'L'], JSON_THROW_ON_ERROR),
    ])->execute();
    $realization->expects($this->once())->method('captureStorylineItemVersions')
      ->willReturnCallback(function (array $storyline_data) use ($database): array {
        $this->assertTrue($database->inTransaction());
        $this->assertArrayNotHasKey('item_capture_contract', $storyline_data['metadata']);
        return (new StorylineRealizationService($database))->captureStorylineItemVersions($storyline_data);
      });
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
      $row = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
      $this->assertSame('old', $row['source_version']);
      $this->assertSame('L', json_decode($row['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR)['bulk']);
      $this->assertSame('{"consumed":true}', $database->query('SELECT state_data FROM {dc_campaign_item_instances} WHERE id = 7')->fetchField());
      $this->assertSame(1, (int) $database->select('dc_canonical_item_publications', 'p')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testUnpinnedStorylineMissingItemRollsBackAttachment(): void {
    [$service, $database, $decisions, , $realization] = $this->configureApplyFixture(
      'npc_guide', NULL, NULL, [], FALSE, [['asset_type' => 'item', 'asset_id' => 'missing']]
    );
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT)');
    $realization->method('captureStorylineItemVersions')
      ->willReturnCallback(fn(array $data): array => (new StorylineRealizationService($database))->captureStorylineItemVersions($data));
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      try {
        $service->apply(1, 'story', $plan['plan_id'], $decisions);
        $this->fail('A missing canonical item must reject attachment.');
      }
      catch (\OutOfBoundsException $exception) {
        $this->assertSame('canonical_item_source_missing:missing', $exception->getMessage());
      }
      $this->assertSame(0, (int) $database->select('dc_campaign_storylines', 's')->countQuery()->execute()->fetchField());
      $this->assertSame(0, (int) $database->select('dc_canonical_item_publications', 'p')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Keeps campaign item state while adding missing definition attributes.
   */
  public function testAttachmentAddsMissingItemAttributesWithoutChangingInstances(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $campaign_item = [
      'item_id' => 'lantern',
      'name' => 'Campaign lantern',
      'item_type' => 'adventuring_gear',
      'level' => 1,
      'rarity' => 'common',
      'schema_version' => '1.0.0',
      'description' => 'Campaign change',
      'traits' => ['weatherproof'],
    ];
    $source_item = [
      'item_id' => 'lantern',
      'name' => 'Old lantern',
      'item_type' => 'adventuring_gear',
      'level' => 1,
      'rarity' => 'common',
      'schema_version' => '1.0.0',
      'description' => 'Original',
      'traits' => ['weatherproof', 'glowing'],
      'bulk' => 'L',
    ];
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1,
      'content_type' => 'item',
      'content_id' => 'lantern',
      'source_content_id' => 'lantern',
      'source_version' => '2.0.0',
      'name' => 'Campaign lantern',
      'tags' => '["weatherproof"]',
      'schema_data' => json_encode($campaign_item, JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern',
      'version' => '1.0.0',
      'source_data' => json_encode([
        'name' => 'Old lantern',
        'level' => 1,
        'rarity' => 'common',
        'tags' => '["weatherproof","glowing"]',
        'schema_data' => json_encode($source_item, JSON_THROW_ON_ERROR),
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN state_data TEXT');
    $database->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN location_ref TEXT');
    $database->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN quantity INTEGER');
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 7,
      'campaign_id' => 1,
      'state_data' => '{"consumed":true}',
      'location_ref' => 'player',
      'quantity' => 0,
    ])->execute();
    $instance = $database->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
      $item = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
      $payload = json_decode($item['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('Campaign lantern', $item['name']);
      $this->assertSame('2.0.0', $item['source_version']);
      $this->assertSame(['weatherproof', 'glowing'], json_decode($item['tags'], TRUE, 512, JSON_THROW_ON_ERROR));
      $this->assertSame('Campaign change', $payload['description']);
      $this->assertSame(['weatherproof', 'glowing'], $payload['traits']);
      $this->assertSame('L', $payload['bulk']);
      $consumer_source = (new CampaignItemDefinitionStorage($database))->load(1, 'lantern');
      $this->assertSame($item['schema_data'], $consumer_source['schema_data']);
      $this->assertSame($instance, $database->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Registry tags can be added even when the item payload is unchanged.
   */
  public function testAttachmentAddsOnlyMissingItemRegistryTags(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $payload = '{"item_id":"lantern","name":"Lantern","item_type":"adventuring_gear","level":1,"rarity":"common","schema_version":"1.0.0"}';
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1,
      'content_type' => 'item',
      'content_id' => 'lantern',
      'source_content_id' => 'lantern',
      'source_version' => '2.0.0',
      'name' => 'Lantern',
      'tags' => '["campaign","shared"]',
      'schema_data' => $payload,
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern',
      'version' => '1.0.0',
      'source_data' => json_encode([
        'name' => 'Lantern',
        'level' => 1,
        'rarity' => 'common',
        'tags' => '["shared","storyline"]',
        'schema_data' => $payload,
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
      $item = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
      $this->assertSame(['campaign', 'shared', 'storyline'], json_decode($item['tags'], TRUE, 512, JSON_THROW_ON_ERROR));
      $this->assertSame($payload, $item['schema_data']);
      $this->assertSame('2.0.0', $item['source_version']);

      $transaction = $database->startTransaction();
      $method = new \ReflectionMethod($service, 'projectCapturedItems');
      $method->invoke($service, 1, $metadata['item_source_captures']);
      unset($transaction);
      $this->assertSame($item, $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Invalid campaign tags cannot be silently discarded by an attachment.
   */
  public function testInvalidItemRegistryTagsRollBackAttachment(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $payload = '{"item_id":"lantern","name":"Lantern","item_type":"adventuring_gear","level":1,"rarity":"common","schema_version":"1.0.0"}';
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1,
      'content_type' => 'item',
      'content_id' => 'lantern',
      'source_content_id' => 'lantern',
      'source_version' => '2.0.0',
      'name' => 'Lantern',
      'tags' => '{}',
      'schema_data' => $payload,
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern',
      'version' => '1.0.0',
      'source_data' => json_encode([
        'name' => 'Lantern',
        'level' => 1,
        'rarity' => 'common',
        'tags' => '["storyline"]',
        'schema_data' => $payload,
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $before = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      try {
        $service->apply(1, 'story', $plan['plan_id'], $decisions);
        $this->fail('Invalid item tags must reject attachment.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_item_tags_invalid:campaign:lantern', $exception->getMessage());
      }
      $this->assertSame($before, $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc());
      $this->assertSame(0, (int) $database->select('dc_campaign_storylines', 's')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Rolls back when combining otherwise valid items would violate the schema.
   */
  public function testInvalidAdditiveItemDefinitionRollsBackAttachment(): void {
    $metadata = [
      'item_capture_contract' => 'published-v1',
      'item_source_captures' => [['item_id' => 'lantern', 'version' => '1.0.0']],
    ];
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide', NULL, NULL, $metadata);
    $item = [
      'item_id' => 'lantern',
      'name' => 'Lantern',
      'item_type' => 'adventuring_gear',
      'level' => 1,
      'rarity' => 'common',
      'schema_version' => '1.0.0',
    ];
    $campaign_item = $item + ['traits' => array_map(static fn(int $i): string => 'trait-' . $i, range(1, 20))];
    $source_item = $item + ['traits' => ['new-trait']];
    $database->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 1,
      'content_type' => 'item',
      'content_id' => 'lantern',
      'source_content_id' => 'lantern',
      'source_version' => '2.0.0',
      'name' => 'Lantern',
      'schema_data' => json_encode($campaign_item, JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'lantern',
      'version' => '1.0.0',
      'source_data' => json_encode([
        'name' => 'Lantern',
        'level' => 1,
        'rarity' => 'common',
        'tags' => '[]',
        'schema_data' => json_encode($source_item, JSON_THROW_ON_ERROR),
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $before = $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc();
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      try {
        $service->apply(1, 'story', $plan['plan_id'], $decisions);
        $this->fail('Invalid item additions must reject attachment.');
      }
      catch (\DomainException $exception) {
        $this->assertStringContainsString('storyline_campaign_item_invalid:lantern:', $exception->getMessage());
      }
      $this->assertSame($before, $database->select('dc_campaign_content_registry', 'i')->fields('i')->execute()->fetchAssoc());
      $this->assertSame(0, (int) $database->select('dc_campaign_storylines', 's')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Attaches the selected draft revision without publishing the template.
   */
  public function testApplyUsesLatestAuthorizedDraftRevision(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $draft = ['draft_id' => 'draft-1', 'revision' => 2, 'updated_at' => 10];
    $drafts->method('findLatestDraftForTemplate')->with('story', TRUE)->willReturnCallback(static function () use (&$draft): array {
      return $draft;
    });
    $drafts->method('getDraftRevisionForViewing')->with('draft-1', 2)->willReturn($draft);
    $source = [
      'draft_id' => 'draft-1',
      'revision' => 2,
      'version' => 'd:example:2',
      'template_data' => ['template_id' => 'story', 'name' => 'Draft story'],
    ];
    $drafts->method('buildCampaignDraftSource')->willReturnCallback(static function (array $selected) use ($source): array {
      return array_replace($source, [
        'revision' => $selected['revision'],
        'version' => 'd:example:' . $selected['revision'],
      ]);
    });
    [$service, $database, $decisions, $manager] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
      'authorship' => ['authored_at' => 1],
    ]);
    $manager->expects($this->never())->method('instantiateStorylineTemplate');
    $manager->expects($this->once())->method('createCampaignStoryline')
      ->willReturnCallback(function (int $campaign_id, array $definition, array $options) use ($database, $source): array {
        $this->assertSame($source['template_data'], $definition);
        $this->assertSame('d:example:2', $options['source_template']['version']);
        $this->assertSame(2, $options['source_template']['draft_revision']);
        $database->insert('dc_campaign_storylines')->fields([
          'id' => 1, 'campaign_id' => $campaign_id, 'storyline_id' => 'instance', 'template_id' => 'story',
          'template_version' => 'd:example:2', 'contract_hash' => 'hash', 'status' => 'available', 'is_primary' => 0, 'updated_at' => 1,
        ])->execute();
        return [
          'storyline_id' => 'instance', 'template_id' => 'story', 'template_version' => 'd:example:2',
          'storyline_data' => ['contacts' => [[
            'entity_id' => 'npc_guide', 'contact_id' => 'guide', 'runtime_entity_id' => 'npc_guide',
            'relationship_state' => ['authored_details' => ['knowledge' => 'Private clue']],
          ]]],
        ];
      });
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
      $this->assertSame(2, $plan['draft_revision']);
      $draft['revision'] = 3;
      $this->assertNotSame($plan['plan_id'], $service->plan(1, 'story', $decisions)['plan_id']);
      $draft['revision'] = 2;
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * Selects against publication time rather than later metadata changes.
   */
  public function testDraftSelectionUsesPublicationTime(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $drafts->method('findLatestDraftForTemplate')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 2, 'updated_at' => 10,
    ]);
    $drafts->method('buildCampaignDraftSource')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 2, 'version' => 'd:example:2',
      'template_data' => ['template_id' => 'story'],
    ]);
    [$older, , $decisions] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
      'authorship' => ['authored_at' => 9],
    ]);
    [$newer] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
      'authorship' => ['authored_at' => 11],
    ]);
    $this->assertSame(2, $older->plan(1, 'story', $decisions)['draft_revision']);
    $this->assertNull($newer->plan(1, 'story', $decisions)['draft_revision']);
  }

  public function testDraftSelectionUsesRevisionForPublishedDraft(): void {
    foreach ([1 => NULL, 2 => NULL, 3 => 3] as $revision => $expected) {
      $drafts = $this->createMock(StorylineAuthoringDraftService::class);
      $account = $this->createMock(AccountInterface::class);
      $account->method('hasPermission')->willReturn(TRUE);
      $drafts->method('findLatestDraftForTemplate')->willReturn([
        'draft_id' => 'draft-1', 'revision' => $revision, 'updated_at' => 10,
      ]);
      $drafts->method('buildCampaignDraftSource')->willReturn([
        'draft_id' => 'draft-1', 'revision' => $revision, 'version' => 'd:example:' . $revision,
        'template_data' => ['template_id' => 'story'],
      ]);
      [$service, , $decisions] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
        'authorship' => ['draft_id' => 'draft-1', 'draft_revision' => 2, 'authored_at' => 10],
      ]);
      $this->assertSame($expected, $service->plan(1, 'story', $decisions)['draft_revision']);
    }
  }

  public function testDraftPlanChangesWhenActorVersionChanges(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $drafts->method('findLatestDraftForTemplate')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 2, 'updated_at' => 10,
    ]);
    $version = '1.0.0';
    $drafts->method('buildCampaignDraftSource')->willReturnCallback(static function () use (&$version): array {
      return [
        'draft_id' => 'draft-1', 'revision' => 2, 'version' => 'd:example:2',
        'template_data' => ['template_id' => 'story', 'metadata' => [
          'actor_capture_contract' => 'published-v1',
          'actor_source_captures' => [['actor_id' => 'guide', 'version' => $version]],
        ]],
      ];
    });
    [$service, , $decisions] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
      'authorship' => ['authored_at' => 1],
    ]);
    $first = $service->plan(1, 'story', $decisions);
    $version = '1.0.1';
    $second = $service->plan(1, 'story', $decisions);
    $this->assertNotSame($first['plan_id'], $second['plan_id']);
    $this->assertSame('1.0.1', $second['actor_source_captures'][0]['version']);
  }

  public function testDraftAttachmentCapturesActorVersionsBeforeCreatingInstance(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $draft = ['draft_id' => 'draft-1', 'revision' => 2, 'updated_at' => 10];
    $drafts->method('findLatestDraftForTemplate')->willReturn($draft);
    $drafts->method('getDraftRevisionForViewing')->willReturn($draft);
    $captures = [['actor_id' => 'npc_guide', 'version' => '1.0.0']];
    $source = [
      'draft_id' => 'draft-1', 'revision' => 2, 'version' => 'd:example:2',
      'template_data' => ['template_id' => 'story', 'metadata' => [
        'actor_capture_contract' => 'published-v1', 'actor_source_captures' => $captures,
      ]],
    ];
    $drafts->method('buildCampaignDraftSource')->willReturn($source);
    [$service, $database, $decisions, $manager, $realization] = $this->configureApplyFixture('npc_guide', $drafts, $account, [
      'authorship' => ['authored_at' => 1],
    ]);
    $realization->expects($this->once())->method('captureStorylineActorVersions')
      ->with($source['template_data'])->willReturn($captures);
    $manager->expects($this->once())->method('createCampaignStoryline')
      ->willReturnCallback(static function () use ($database): array {
        $database->insert('dc_campaign_storylines')->fields([
          'id' => 1, 'campaign_id' => 1, 'storyline_id' => 'instance', 'template_id' => 'story',
          'template_version' => 'd:example:2', 'contract_hash' => 'hash', 'status' => 'available', 'is_primary' => 0, 'updated_at' => 1,
        ])->execute();
        return [
          'storyline_id' => 'instance', 'template_id' => 'story', 'template_version' => 'd:example:2',
          'storyline_data' => ['contacts' => [[
            'entity_id' => 'npc_guide', 'contact_id' => 'guide', 'runtime_entity_id' => 'npc_guide',
            'relationship_state' => ['authored_details' => ['knowledge' => 'Private clue']],
          ]]],
        ];
      });
    $previous = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $this->assertTrue($service->apply(1, 'story', $plan['plan_id'], $decisions)['applied']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testFailedInformationDeliveryRollsBackAttachment(): void {
    [$service, $database, $decisions] = $this->configureApplyFixture('missing');
    $previous_container = $this->installApplyContainer($database);
    try {
      $plan = $service->plan(1, 'story', $decisions);
      $before = $database->select('dc_campaign_districts', 'r')->fields('r')->condition('room_id', 'gateway')->execute()->fetchAssoc();
      try {
        $service->apply(1, 'story', $plan['plan_id'], $decisions);
        $this->fail('Missing report recipient should reject attachment.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('was not realized', $exception->getMessage());
      }
      $this->assertSame(0, (int) $database->select('dc_campaign_storylines', 's')->countQuery()->execute()->fetchField());
      $this->assertSame($before, $database->select('dc_campaign_districts', 'r')->fields('r')->condition('room_id', 'gateway')->execute()->fetchAssoc());
    }
    finally {
      $previous_container ? \Drupal::setContainer($previous_container) : \Drupal::unsetContainer();
    }
  }

  public function testPreviewRejectsUnavailableRoomSnapshotAndExistingPlacement(): void {
    [$service, $database, $decisions] = $this->configureApplyFixture('npc_guide');
    $database->delete('dc_campaign_maps')->condition('dungeon_id', 'story-instance')->execute();
    $plan = $service->plan(1, 'story', $decisions);
    $codes = array_column($plan['findings'], 'code');
    $this->assertContains('published_room_definition_snapshot_unavailable', $codes, json_encode($plan['findings'], JSON_THROW_ON_ERROR));
    $this->assertContains('campaign_room_placement_already_exists', $codes);
    $this->assertFalse($plan['can_apply']);
  }

  public function testReusedSettingDoesNotRequireOrCreateAnotherGateway(): void {
    [$service, $database] = $this->configureApplyFixture('npc_guide');
    $previous_container = $this->installApplyContainer($database);
    try {
      $before = $database->select('dc_campaign_districts', 'r')->fields('r')
        ->condition('room_id', 'gateway')->execute()->fetchAssoc();
      $plan = $service->plan(1, 'story');
      $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
      $this->assertNotContains('create_campaign_storyline_gateway', array_column($plan['operations'], 'operation'));
      $result = $service->apply(1, 'story', $plan['plan_id']);
      $this->assertTrue($result['applied']);
      $this->assertSame($before, $database->select('dc_campaign_districts', 'r')->fields('r')
        ->condition('room_id', 'gateway')->execute()->fetchAssoc());
      $this->assertSame(0, (int) $database->select('dc_campaign_connections', 'c')->countQuery()->execute()->fetchField());
    }
    finally {
      $previous_container ? \Drupal::setContainer($previous_container) : \Drupal::unsetContainer();
    }
  }

  public function testAdditionalReusedSettingDoesNotRequireGatewayDecisions(): void {
    [$service] = $this->configureApplyFixture('npc_guide', NULL, NULL, [], TRUE);
    $plan = $service->plan(1, 'story');
    $this->assertTrue($plan['can_apply'], json_encode($plan['findings'], JSON_THROW_ON_ERROR));
    $this->assertNotContains('create_campaign_storyline_gateway', array_column($plan['operations'], 'operation'));
    $settings = array_column($plan['setting_placements'], NULL, 'source_dungeon_id');
    $this->assertSame('second-instance', $settings['second-dungeon']['runtime_dungeon_id']);
    $this->assertSame('second-placement', $settings['second-dungeon']['entry_runtime_room_id']);
    $this->assertSame('', $settings['second-dungeon']['campaign_gateway_room_id']);
  }

  public function testReusedSettingRejectsDifferentSourceVersion(): void {
    [$service, $database] = $this->configureApplyFixture('npc_guide');
    $database->update('dc_campaign_maps')->fields([
      'dungeon_data' => json_encode([
        'source_version_id' => 'different-version',
        'rooms' => [['room_id' => 'story-placement']],
      ], JSON_THROW_ON_ERROR),
    ])->condition('dungeon_id', 'story-instance')->execute();
    $plan = $service->plan(1, 'story');
    $this->assertFalse($plan['can_apply']);
    $this->assertContains('campaign_dungeon_source_version_conflict', array_column($plan['findings'], 'code'));
  }

  public function testReusedSettingDoesNotChooseBetweenMultipleInstances(): void {
    [$service, $database] = $this->configureApplyFixture('npc_guide');
    $database->insert('dc_campaign_maps')->fields([
      'id' => 3, 'campaign_id' => 1, 'dungeon_id' => 'another-instance',
      'source_dungeon_id' => 'story-dungeon',
      'dungeon_data' => '{"source_version_id":"version-1","rooms":[]}', 'updated' => 1,
    ])->execute();
    $plan = $service->plan(1, 'story');
    $this->assertFalse($plan['can_apply']);
    $this->assertContains('campaign_dungeon_source_instance_ambiguous', array_column($plan['findings'], 'code'));
    $this->assertNotContains('reuse_published_dungeon', array_column($plan['operations'], 'operation'));
  }

  private function installApplyContainer(Connection $database): ?\Psr\Container\ContainerInterface {
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_narrative_context_service', new ActorNarrativeContextService($database));
    $state = $this->createMock(CampaignStateService::class);
    $state->method('getState')->willReturn(['state' => []]);
    $container->set('dungeoncrawler_content.campaign_state_service', $state);
    $container->set('dungeoncrawler_content.canonical_definitions', new CanonicalDefinitionService($database, new DefinitionSchemaValidator()));
    \Drupal::setContainer($container);
    return $previous;
  }

  private function configureApplyFixture(string $recipient, ?StorylineAuthoringDraftService $drafts = NULL, ?AccountInterface $account = NULL, array $metadata = [], bool $with_second_setting = FALSE, array $asset_references = []): array {
    $manifest = [
      'dungeons' => [['dungeon_id' => 'story-dungeon']],
      'rooms' => [['room_id' => 'story-room', 'dungeon_id' => 'story-dungeon']],
      'entry_point' => ['dungeon_id' => 'story-dungeon', 'room_id' => 'story-room'],
    ];
    if ($with_second_setting) {
      $manifest['dungeons'][] = ['dungeon_id' => 'second-dungeon'];
      $manifest['rooms'][] = ['room_id' => 'second-room', 'dungeon_id' => 'second-dungeon'];
    }
    [$service, $db, $manager, $resolver, $connector, $realization] = $this->createService($manifest, ['valid' => TRUE, 'errors' => []], $metadata, $drafts, $account);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, published_version_id TEXT, publication_status TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (room_id TEXT, version_id TEXT, version TEXT, payload_hash TEXT)');
    $db->query("INSERT INTO {dungeoncrawler_content_dungeons} VALUES ('story-dungeon', 'version-1', 'published')");
    $db->query("INSERT INTO {dungeoncrawler_content_rooms} VALUES ('story-room', 'room-version-1', 'published')");
    $db->query("INSERT INTO {dungeoncrawler_content_room_versions} VALUES ('story-room', 'room-version-1', '1', 'hash')");
    $published = [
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
    ];
    $resolver->method('resolvePublishedDungeonSource')->willReturnCallback(static function (array $source) use ($published): array {
      if ($source['dungeon_id'] === 'second-dungeon') {
        return [
          'source' => ['version_id' => 'version-1'],
          'version_row' => ['payload_hash' => 'hash'],
          'aggregate' => ['room_placements' => [[
            'room_id' => 'second-room', 'placement_id' => 'second-placement', 'version_id' => 'room-version-1',
          ]]],
        ];
      }
      return $published;
    });
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'existing', 'source_dungeon_id' => 'existing',
      'dungeon_data' => json_encode(['rooms' => [['room_id' => 'gateway']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $db->insert('dc_campaign_maps')->fields([
      'id' => 2, 'campaign_id' => 1, 'dungeon_id' => 'story-instance', 'source_dungeon_id' => 'story-dungeon',
      'dungeon_data' => json_encode(['source_version_id' => 'version-1', 'rooms' => [['room_id' => 'story-placement']]], JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $rooms = ['gateway' => 'gateway', 'story-placement' => 'story-room'];
    if ($with_second_setting) {
      $db->query("INSERT INTO {dungeoncrawler_content_dungeons} VALUES ('second-dungeon', 'version-1', 'published')");
      $db->query("INSERT INTO {dungeoncrawler_content_rooms} VALUES ('second-room', 'room-version-1', 'published')");
      $db->query("INSERT INTO {dungeoncrawler_content_room_versions} VALUES ('second-room', 'room-version-1', '1', 'hash')");
      $db->insert('dc_campaign_maps')->fields([
        'id' => 3, 'campaign_id' => 1, 'dungeon_id' => 'second-instance', 'source_dungeon_id' => 'second-dungeon',
        'dungeon_data' => json_encode(['source_version_id' => 'version-1', 'rooms' => [['room_id' => 'second-placement']]], JSON_THROW_ON_ERROR), 'updated' => 1,
      ])->execute();
      $rooms['second-placement'] = 'second-room';
    }
    foreach ($rooms as $room_id => $source_id) {
      $db->insert('dc_campaign_districts')->fields([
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
      'storyline_data' => ['metadata' => $metadata, 'asset_references' => $asset_references, 'contacts' => [[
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
    return [$service, $db, ['campaign_gateway_room_id' => 'gateway', 'travel_distance' => 1], $manager, $realization];
  }

  private function createService(array $manifest = [], array $validation = ['valid' => TRUE, 'errors' => []], array $metadata = [], ?StorylineAuthoringDraftService $drafts = NULL, ?AccountInterface $account = NULL): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    foreach ([
      'dc_campaigns' => 'id INTEGER PRIMARY KEY, campaign_data TEXT',
      'dc_campaign_characters' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, type TEXT, instance_id TEXT, state_data TEXT, updated INTEGER, hp_current INTEGER',
      'dc_campaign_relationships' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, attitude TEXT',
      'dc_campaign_subject_registry' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER',
      'dc_campaign_storylines' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, storyline_id TEXT, template_id TEXT, template_version TEXT, contract_hash TEXT, status TEXT, is_primary INTEGER, updated_at INTEGER',
      'dc_campaign_maps' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, dungeon_data TEXT, updated INTEGER',
      'dc_campaign_districts' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, room_id TEXT, name TEXT, source_room_id TEXT, environment_tags TEXT, layout_data TEXT, updated INTEGER',
      'dc_campaign_connections' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, updated INTEGER',
      'dc_campaign_content_registry' => 'id INTEGER PRIMARY KEY, campaign_id INTEGER, content_id TEXT, source_content_id TEXT, source_version TEXT, content_type TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER',
      'dc_canonical_item_publications' => 'item_id TEXT, version TEXT, source_data TEXT',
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
      'updated_at' => 100,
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
      $drafts ?? $this->createMock(StorylineAuthoringDraftService::class),
      $account ?? $this->createMock(AccountInterface::class),
    ), $db, $manager, $resolver, $connector, $realization];
  }

}
