<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestGoalContract;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Ensures GM-only gm_notes never reaches template or player projections.
 *
 * Audited reader paths:
 * - QuestGoalContract::view() player vs gm.
 * - CanonicalQuestTemplateService::describeQuests() author input.
 * - QuestGeneratorService::findTemplatesForLevel() generator pool.
 * - StorylineQuestRecordBuilder publishes gm_notes only into the GM-facing
 *   canonical quest record, never into objectives, rewards, or tags.
 *
 * @group dungeoncrawler_content
 */
class QuestPlayerProjectionPrivacyTest extends UnitTestCase {

  private const SECRET = 'GM-only: the gate is trapped with a rune.';

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\QuestGoalContract::view
   */
  public function testGoalViewExcludesGmNotesFromPlayerAndIncludesForGm(): void {
    $goal = [
      'goal_text' => 'Seal the gate',
      'approaches' => [[
        'approach_id' => 'force',
        'label' => 'Force the gate',
        'visibility' => 'known',
        'reveal_when' => NULL,
        'objective_ids' => ['seal-step'],
        'outcome_label' => 'The gate is forced',
        'rewards' => ['items' => [['item_id' => 'gate-key', 'quantity' => 1]]],
      ]],
      'revealed' => ['force'],
      'resolved' => NULL,
      'open_resolution' => TRUE,
      'gm_notes' => self::SECRET,
    ];

    $player = QuestGoalContract::view($goal, 'player');
    $this->assertArrayNotHasKey('gm_notes', $player);
    $this->assertArrayNotHasKey('open_resolution', $player);
    $this->assertSame(TRUE, $player['other_ways']);
    $this->assertArrayNotHasKey('visibility', $player['ways'][0]);
    $this->assertArrayNotHasKey('objective_ids', $player['ways'][0]);
    $this->assertArrayNotHasKey('changes_reward', $player['ways'][0]);
    $this->assertStringNotContainsString(self::SECRET, json_encode($player, JSON_THROW_ON_ERROR));

    $gm = QuestGoalContract::view($goal, 'gm');
    $this->assertSame(self::SECRET, $gm['gm_notes']);
    $this->assertSame(TRUE, $gm['open_resolution']);
    $this->assertSame('known', $gm['ways'][0]['visibility']);
    $this->assertSame(['seal-step'], $gm['ways'][0]['objective_ids']);
    $this->assertSame(TRUE, $gm['ways'][0]['changes_reward']);
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\QuestGoalContract::view
   */
  public function testGoalViewUsesEmptyGmNotesWhenAbsent(): void {
    $goal = [
      'goal_text' => 'Collect rocks',
      'approaches' => [],
      'revealed' => [],
      'resolved' => NULL,
      'open_resolution' => FALSE,
    ];
    $this->assertSame('', QuestGoalContract::view($goal, 'gm')['gm_notes']);
    $this->assertArrayNotHasKey('gm_notes', QuestGoalContract::view($goal, 'player'));
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService::describeQuests
   */
  public function testDescribeQuestsNeverSelectsOrReturnsGmNotes(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, objectives_schema TEXT, gm_notes TEXT)');
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'seal-quest',
      'version' => '1.0.0',
      'name' => 'Seal the Gate',
      'description' => 'Seal it.',
      'quest_type' => 'module_story',
      'storyline_template_id' => 'seal-story',
      'entry_point_actor_id' => 'warden',
      'entry_point_location_id' => 'gate-yard',
      'objectives_schema' => '[{"phase":"seal","objectives":[{"objective_id":"seal-step","type":"explore","description":"Seal the gate."}]}]',
      'gm_notes' => self::SECRET,
    ])->execute();

    $described = (new CanonicalQuestTemplateService($db))->describeQuests(['seal-quest']);
    $this->assertCount(1, $described['quests']);
    $quest = $described['quests'][0];
    $this->assertSame('seal-quest', $quest['task_id']);
    $this->assertSame('module_story', $quest['quest_type']);
    $this->assertArrayNotHasKey('gm_notes', $quest);
    $this->assertStringNotContainsString(self::SECRET, json_encode($described, JSON_THROW_ON_ERROR));
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\QuestGeneratorService::findTemplatesForLevel
   */
  public function testFindTemplatesForLevelNeverSelectsGmNotes(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (id INTEGER, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT, objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT, created_at INTEGER, updated_at INTEGER)');
    $db->insert('dc_canonical_quests')->fields([
      'id' => 1,
      'template_id' => 'seal-quest',
      'version' => '1.0.0',
      'name' => 'Seal the Gate',
      'description' => 'Seal it.',
      'quest_type' => 'module_story',
      'level_min' => 1,
      'level_max' => 5,
      'tags' => '["gate"]',
      'prerequisites' => '{}',
      'estimated_duration_minutes' => 20,
      'storyline_template_id' => 'seal-story',
      'entry_point_actor_id' => 'warden',
      'entry_point_location_id' => 'gate-yard',
      'contract_hash' => 'hash',
      'objectives_schema' => '[]',
      'rewards_schema' => '{}',
      'story_impact' => '{}',
      'gm_notes' => self::SECRET,
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();

    $service = (new \ReflectionClass(QuestGeneratorService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(QuestGeneratorService::class, 'database'))->setValue($service, $db);
    $templates = (new \ReflectionMethod(QuestGeneratorService::class, 'findTemplatesForLevel'))->invoke($service, 3);

    $this->assertCount(1, $templates);
    $this->assertSame('seal-quest', $templates[0]['template_id']);
    $this->assertArrayNotHasKey('gm_notes', $templates[0]);
    $this->assertStringNotContainsString(self::SECRET, json_encode($templates, JSON_THROW_ON_ERROR));
  }

}
