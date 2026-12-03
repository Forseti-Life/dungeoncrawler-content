<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

class StorylineActorContinuityTest extends UnitTestCase {

  public function testNewCampaignActorStartsFromCanonicalSheetWithoutRegeneration(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'role' => 'broker', 'lifecycle_state' => 'canonical_template',
      'status' => 1, 'level' => 8, 'hp_current' => 31, 'hp_max' => 31,
      'armor_class' => 22, 'state_data' => '{"description":"Original history","stats":{"currentHp":31}}',
      'character_data' => '{"name":"Guide","backstory":"Original history"}',
    ])->execute();
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->never())->method('enqueueNpcSheetGeneration');
    $service = new StorylineRealizationService($db, $sheets);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Different storyline'));

    $instance = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
    $this->assertSame(17, (int) $instance['source_character_id']);
    $this->assertSame(31, (int) $instance['hp_current']);
    $this->assertSame(22, (int) $instance['armor_class']);
    $this->assertSame('Original history', json_decode($instance['state_data'], TRUE)['description']);
    $this->assertSame('Original history', json_decode($instance['character_data'], TRUE)['backstory']);
    $this->assertSame(8, (int) $instance['level']);
  }

  public function testRolledBackRealizationDoesNotStartSheetWorker(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(4, 'new-guide', $this->isType('array'), FALSE, TRUE);
    $sheets->expects($this->never())->method('launchDetachedWorker');
    $service = new StorylineRealizationService($db, $sheets);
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
      ->with(4, 'new-guide', $this->isType('array'), FALSE, TRUE);
    $sheets->expects($this->once())->method('launchDetachedWorker');
    $service = new StorylineRealizationService($db, $sheets);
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
    $db->query('CREATE TABLE {dc_campaign_content_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, content_type TEXT, content_id TEXT)');
    return $db;
  }

  private function storyline(string $id, string $notes): array {
    return ['storyline_data' => ['contacts' => [[
      'entity_type' => 'campaign_npc', 'entity_id' => $id,
      'display_name' => 'Guide', 'notes' => $notes,
    ]]]];
  }

}
