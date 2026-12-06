<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;
use Drupal\dungeoncrawler_content\Form\CampaignDeleteForm;
use Drupal\dungeoncrawler_content\Service\StorylineQuestSourceBindingStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests campaign deletion character-preservation helpers.
 *
 * @group dungeoncrawler_content
 * @group campaign
 */
class CampaignDeleteFormTest extends UnitTestCase {

  /**
   * Deletion stops before any data is detached or removed.
   */
  public function testDeletionRejectsUncomposedAndOrphanedBindings(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (id INTEGER, campaign_id INTEGER, quest_id TEXT, status TEXT, quest_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_quest_source_bindings} (campaign_quest_id INTEGER, campaign_id INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17,
      'campaign_id' => 1,
      'state_data' => '{"storyline_actor_source_hash":"uncomposed"}',
    ])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 8,
      'campaign_id' => 1,
      'quest_id' => 'quest',
      'status' => 'completed',
      'quest_data' => '{}',
    ])->execute();
    $form = new CampaignDeleteForm($db, $this->createMock(TimeInterface::class), $this->createMock(AccountProxyInterface::class));
    $campaign = new \ReflectionProperty(CampaignDeleteForm::class, 'campaign');
    $campaign->setValue($form, (object) ['id' => 1, 'name' => 'Campaign']);
    $form_data = [];
    $state = $this->createMock(FormStateInterface::class);
    try {
      $form->submitForm($form_data, $state);
      $this->fail('A marked actor must stop campaign deletion.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:17', $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->execute();
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{'])->execute();
    try {
      $form->submitForm($form_data, $state);
      $this->fail('Malformed completed quest data must stop campaign deletion.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('storyline_quest_binding_marker_data_invalid', $exception->getMessage());
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->insert('dc_storyline_quest_source_bindings')->fields(['campaign_quest_id' => 99, 'campaign_id' => 1])->execute();
    try {
      $form->submitForm($form_data, $state);
      $this->fail('An orphaned quest binding must stop campaign deletion.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_quest_binding_deletion_unavailable:99', $exception->getMessage());
    }
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters}')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quests}')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
    (new StorylineQuestSourceBindingStorage($db))->assertCampaignDeletionReady(2);
  }

  /**
   * @covers ::buildDetachedPlayerCharacterFields
   */
  public function testBuildDetachedPlayerCharacterFieldsUsesUuidForRosterInstance(): void {
    $form = new CampaignDeleteForm(
      $this->createMock(Connection::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(AccountProxyInterface::class),
      NULL,
    );

    $method = new \ReflectionMethod($form, 'buildDetachedPlayerCharacterFields');
    $method->setAccessible(TRUE);

    $fields = $method->invoke($form, (object) [
      'id' => 42,
      'uuid' => 'library-uuid-42',
      'instance_id' => 'pc-12-42',
    ], 1234567890);

    $this->assertSame(0, $fields['campaign_id']);
    $this->assertSame(0, $fields['character_id']);
    $this->assertSame('library-uuid-42', $fields['instance_id']);
    $this->assertSame('roster', $fields['location_type']);
    $this->assertSame('', $fields['location_ref']);
    $this->assertSame(0, $fields['position_q']);
    $this->assertSame(0, $fields['position_r']);
    $this->assertSame('', $fields['last_room_id']);
    $this->assertSame(0, $fields['is_active']);
    $this->assertSame(1234567890, $fields['updated']);
    $this->assertSame(1234567890, $fields['changed']);
  }

  /**
   * @covers ::isPreservablePlayerCharacter
   */
  public function testOnlyPlayerPcRowsArePreserved(): void {
    $form = new CampaignDeleteForm(
      $this->createMock(Connection::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(AccountProxyInterface::class),
      NULL,
    );

    $method = new \ReflectionMethod($form, 'isPreservablePlayerCharacter');
    $method->setAccessible(TRUE);

    $this->assertTrue($method->invoke($form, (object) [
      'uid' => 7,
      'type' => 'pc',
      'role' => 'player',
    ]));
    $this->assertFalse($method->invoke($form, (object) [
      'uid' => 7,
      'type' => 'npc',
      'role' => 'player',
    ]));
    $this->assertFalse($method->invoke($form, (object) [
      'uid' => 0,
      'type' => 'pc',
      'role' => 'player',
    ]));
  }

}
