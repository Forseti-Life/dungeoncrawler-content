<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Covers draft-owned quest publication classification and ownership checks.
 */
class StorylineQuestPublicationClassificationTest extends TestCase {

  public function testPendingPublicationClassifiesAuthoredQuest(): void {
    $payload = [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'find-rock', 'goal_text' => 'Find the collectible rock'],
        ],
      ],
    ];
    $stages = [
      'cross_references' => [
        'errors' => [
          "Linked quest 'find-rock' is missing from canonical quest templates.",
          "Linked quest 'external-quest' is missing from canonical quest templates.",
        ],
      ],
    ];
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftPendingPublication');
    $result = $method->invoke(NULL, $payload, $stages, 'story');
    $this->assertSame([[
      'entity_type' => 'quest',
      'entity_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock'),
      'message' => 'Find the collectible rock (quest) is authored and pending canonical publication.',
    ]], $result[0]);
    $this->assertArrayHasKey(
      "Linked quest 'find-rock' is missing from canonical quest templates.",
      $result[1],
    );
    $this->assertSame([
      "Linked quest 'find-rock' is missing from canonical quest templates." => 'cross_references',
    ], $result[2]);
    $this->assertArrayNotHasKey(
      "Linked quest 'external-quest' is missing from canonical quest templates.",
      $result[1],
    );
  }

  public function testOwnershipValidationAllowsDraftOwnedQuestWithoutCanonicalRow(): void {
    [$manager] = $this->managerWithQuestRows([]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testOwnershipValidationStillRejectsMissingExternalQuest(): void {
    [$manager] = $this->managerWithQuestRows([]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['external-quest' => ['quest_id' => 'external-quest']], '', $findings);
    $this->assertSame([
      "Linked quest 'external-quest' is missing from canonical quest templates.",
    ], $errors);
    $this->assertSame('linked_quest_template_missing', $findings[0]['code']);
  }

  public function testOwnershipValidationRejectsWrongOwnerEvenForDraftOwnedQuestId(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'find-rock', 'storyline_template_id' => 'other-story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([
      "Linked quest 'find-rock' has canonical storyline_template_id 'other-story' but storyline template is 'story'.",
    ], $errors);
  }

  public function testOwnershipValidationAcceptsQuestOwnedByStoryline(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'find-rock', 'storyline_template_id' => 'story', 'story_impact' => '{"storyline_id":"story"}'],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['find-rock' => ['quest_id' => 'find-rock']], '', $findings, ['find-rock']);
    $this->assertSame([], $errors);
  }

  public function testOwnershipValidationRejectsExternalQuestWithoutPin(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership($manager, 'story', ['external-quest' => ['quest_id' => 'external-quest']], '', $findings);
    $this->assertSame([
      "Linked quest 'external-quest' is missing a pinned canonical quest version.",
    ], $errors);
    $this->assertSame('linked_quest_pin_unavailable', $findings[0]['code']);
  }

  public function testOwnershipValidationRejectsUnavailablePinnedVersion(): void {
    [$manager] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $findings = [];
    $errors = $this->invokeOwnership(
      $manager,
      'story',
      ['external-quest' => ['quest_id' => 'external-quest']],
      '',
      $findings,
      [],
      ['external-quest' => '2.0.0'],
    );
    $this->assertSame([
      "Linked quest 'external-quest' pinned version '2.0.0' is unavailable in canonical quest publications.",
    ], $errors);
    $this->assertSame('linked_quest_pin_unavailable', $findings[0]['code']);
  }

  public function testOwnershipValidationAcceptsPinnedPublishedQuest(): void {
    [$manager, $database] = $this->managerWithQuestRows([
      ['template_id' => 'external-quest', 'storyline_template_id' => 'story', 'story_impact' => NULL],
    ]);
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $database->insert('dc_canonical_quest_publications')->fields([
      'template_id' => 'external-quest', 'version' => '2.0.0', 'source_hash' => str_repeat('b', 64),
    ])->execute();
    $findings = [];
    $errors = $this->invokeOwnership(
      $manager,
      'story',
      ['external-quest' => ['quest_id' => 'external-quest']],
      '',
      $findings,
      [],
      ['external-quest' => '2.0.0'],
    );
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testLinkedQuestSyncPreservesExternalLinks(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'synchronizeLinkedQuestsWithTasks');
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock');
    $result = $method->invoke($service, 'story', [
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      'find-rock' => ['quest_id' => 'find-rock', 'chapter_id' => 'old-chapter', 'scene_id' => '', 'status' => 'available'],
    ], [
      ['task_id' => 'find-rock', 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ]);
    $this->assertEquals([
      'external-quest' => ['quest_id' => 'external-quest', 'chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'status' => 'active'],
      $scoped_id => ['quest_id' => $scoped_id, 'chapter_id' => 'chapter-b', 'scene_id' => 'scene-b', 'status' => 'available'],
    ], $result);
  }

  private function invokeOwnership(
    StorylineManagerService $manager,
    string $storyline_id,
    array $linked_quests,
    string $source_storyline_id,
    array &$findings,
    array $draft_owned_quest_ids = [],
    array $quest_version_pins = [],
  ): array {
    $method = new \ReflectionMethod(StorylineManagerService::class, 'validateCanonicalLinkedQuestStorylineOwnership');
    return $method->invokeArgs($manager, [
      $storyline_id,
      $linked_quests,
      $source_storyline_id,
      &$findings,
      $draft_owned_quest_ids,
      $quest_version_pins,
    ]);
  }

  private function managerWithQuestRows(array $rows): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT PRIMARY KEY, storyline_template_id TEXT, story_impact TEXT, gm_notes TEXT)');
    foreach ($rows as $row) {
      $database->insert('dc_canonical_quests')->fields($row)->execute();
    }
    $reflection = new \ReflectionClass(StorylineManagerService::class);
    $manager = $reflection->newInstanceWithoutConstructor();
    $property = $reflection->getProperty('database');
    $property->setValue($manager, $database);
    return [$manager, $database];
  }

}
