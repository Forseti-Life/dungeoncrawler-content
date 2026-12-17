<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Exception\StorylineQuestModelMigrationException;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies the read-time journal_entries -> chapters/scenes migration.
 *
 * @group dungeoncrawler_content
 */
class StorylineChapterSceneMigrationTest extends UnitTestCase {

  private function service(): StorylineAuthoringDraftService {
    return (new \ReflectionClass(StorylineAuthoringDraftService::class))
      ->newInstanceWithoutConstructor();
  }

  private function migrate(StorylineAuthoringDraftService $service, array $payload): array {
    return (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'migrateQuestModelPayload'))
      ->invoke($service, $payload);
  }

  private function ficturePayload(array $flow): array {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $payload = $fixture['payload'];
    $payload['schema_version'] = 'journal-model-v0';
    unset($payload['process_flow']['chapters'], $payload['process_flow']['scenes']);
    $payload['process_flow'] = $flow + $payload['process_flow'];
    $payload['process_flow']['tasks'] = $flow['tasks'] ?? [];
    $payload['process_flow']['objective_completion_criteria'] = [];
    $payload['process_flow']['objectives'] = [];
    return $payload;
  }

  private function assertSchemaValid(array $payload): void {
    $schema = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $findings = (new DefinitionSchemaValidator())->validate($schema, $payload);
    $this->assertSame([], $findings, json_encode($findings, JSON_PRETTY_PRINT));
  }

  public function testSingleChapterLegacyJournalMigratesWithDefaultTriggers(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'journal_entries' => [
        [
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-open',
          'order' => 1,
          'title' => 'Opening',
          'summary' => 'The gate opens.',
        ],
        [
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-road',
          'order' => 2,
          'title' => 'Road',
          'summary' => 'Travel begins.',
        ],
      ],
    ]));
    $flow = $migrated['process_flow'];
    $this->assertArrayNotHasKey('journal_entries', $flow);
    $this->assertSame('journal-model-v1', $migrated['schema_version']);
    $this->assertSame([[
      'chapter_id' => 'chapter-one',
      'order' => 1,
      'title' => 'Chapter 1',
    ]], $flow['chapters']);
    $this->assertSame(['scene-open', 'scene-road'], array_column($flow['scenes'], 'scene_id'));
    $this->assertSame([1, 2], array_column($flow['scenes'], 'order'));
    $this->assertSame(['type' => 'storyline_entry'], $flow['scenes'][0]['trigger']);
    $this->assertSame(['type' => 'previous_scene_complete'], $flow['scenes'][1]['trigger']);
    $this->assertSchemaValid($migrated);
    $this->assertSame(json_encode($migrated), json_encode($this->migrate($service, $migrated)));
    $this->assertSame([], $service->getMigrationWarnings());
  }

  public function testMultiChapterOrderFollowsFirstAppearanceAndNormalizesOrder(): void {
    $service = $this->service();
    $payload = $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [
        [
          'chapter_id' => 'chapter-b',
          'scene_id' => 'scene-1',
          'order' => 2,
          'title' => 'First',
          'summary' => 'First scene.',
        ],
        [
          'chapter_id' => 'chapter-a',
          'scene_id' => 'scene-2',
          'order' => 1,
          'title' => 'Second',
          'summary' => 'Second scene.',
        ],
        [
          'chapter_id' => 'chapter-b',
          'scene_id' => 'scene-3',
          'order' => 2,
          'title' => 'Duplicate order',
          'summary' => 'Third scene.',
        ],
      ],
    ]);
    $migrated = $this->migrate($service, $payload);
    $flow = $migrated['process_flow'];
    $this->assertSame(['chapter-b', 'chapter-a'], array_column($flow['chapters'], 'chapter_id'));
    $this->assertSame([1, 2], array_column($flow['chapters'], 'order'));
    $this->assertSame(['scene-1', 'scene-3', 'scene-2'], array_column($flow['scenes'], 'scene_id'));
    $this->assertSame([2, 3, 1], array_column($flow['scenes'], 'order'));
    $this->assertSame(['chapter-b', 'chapter-b', 'chapter-a'], array_column($flow['scenes'], 'chapter_id'));
    $this->assertSchemaValid($migrated);
  }

  public function testEmptyJournalProducesEmptyTitledChapter(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [],
    ]));
    $flow = $migrated['process_flow'];
    $this->assertCount(1, $flow['chapters']);
    $this->assertNotEmpty($flow['chapters'][0]['chapter_id']);
    $this->assertSame(1, $flow['chapters'][0]['order']);
    $this->assertSame('Chapter 1', $flow['chapters'][0]['title']);
    $this->assertSame([], $flow['scenes']);
    $this->assertSchemaValid($migrated);
  }

  public function testLegacyFreeTextTriggerBecomesConditionWithWarning(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [[
        'scene_id' => 'scene-open',
        'title' => 'Opening',
        'summary' => 'Opening scene.',
        'trigger' => 'Speak to the ferryman',
      ]],
    ]));
    $trigger = $migrated['process_flow']['scenes'][0]['trigger'];
    $this->assertSame('storyline_entry', $trigger['type']);
    $this->assertSame('Speak to the ferryman', $trigger['condition']);
    $codes = array_column($service->getMigrationWarnings(), 'code');
    $this->assertContains('scene_trigger_condition_mismatch', $codes);
    $this->assertSchemaValid($migrated);
  }

  public function testLegacyAnnotationsAndTypedTriggerArePreserved(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [
        [
          'scene_id' => 'scene-one',
          'title' => 'One',
          'summary' => 'One scene.',
          'trigger' => ['type' => 'storyline_entry', 'condition' => 'Begin the storyline'],
          'entry_text' => 'Read aloud.',
          'themes' => ['mystery'],
          'character_ids' => ['guide'],
          'central_conflict' => 'Trust',
          'dramatic_function' => 'Setup',
          'room_ids' => ['room-a'],
          'relationship_changes' => [['source_actor_id' => 'a', 'target_actor_id' => 'b', 'before' => 0, 'after' => 10, 'reason' => 'trust']],
        ],
        [
          'scene_id' => 'scene-two',
          'title' => 'Two',
          'summary' => 'Two scene.',
          'trigger' => ['type' => 'previous_scene_complete', 'ref_id' => 'scene-one'],
        ],
      ],
    ]));
    $scenes = $migrated['process_flow']['scenes'];
    $this->assertSame('Read aloud.', $scenes[0]['entry_text']);
    $this->assertSame(['mystery'], $scenes[0]['themes']);
    $this->assertSame(['guide'], $scenes[0]['character_ids']);
    $this->assertSame('Trust', $scenes[0]['central_conflict']);
    $this->assertSame('Setup', $scenes[0]['dramatic_function']);
    $this->assertSame(['room-a'], $scenes[0]['room_ids']);
    $this->assertSame('a', $scenes[0]['relationship_changes'][0]['source_actor_id']);
    $this->assertSame(['type' => 'previous_scene_complete', 'ref_id' => 'scene-one'], $scenes[1]['trigger']);
    $this->assertSame([], $service->getMigrationWarnings());
    $this->assertSchemaValid($migrated);
  }

  public function testAmbiguousTaskSceneBindingWarnsAndUnlockConflictWarns(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'tasks' => [
        ['task_id' => 'task-b', 'chapter_id' => 'chapter-one', 'scene_id' => 'scene-late', 'unlocks_to' => 'task-a', 'goal' => ['goal_id' => 'goal-b', 'text' => 'B', 'completion' => 'any_approach'], 'approaches' => []],
        ['task_id' => 'task-a', 'chapter_id' => 'chapter-one', 'scene_id' => 'scene-early', 'goal' => ['goal_id' => 'goal-a', 'text' => 'A', 'completion' => 'any_approach'], 'approaches' => []],
        ['task_id' => 'task-c', 'chapter_id' => 'chapter-one', 'goal' => ['goal_id' => 'goal-c', 'text' => 'C', 'completion' => 'any_approach'], 'approaches' => []],
      ],
      'journal_entries' => [
        ['scene_id' => 'scene-late', 'order' => 2, 'title' => 'Late', 'summary' => 'Late.'],
        ['scene_id' => 'scene-early', 'order' => 1, 'title' => 'Early', 'summary' => 'Early.'],
      ],
    ]));
    $codes = array_column($service->getMigrationWarnings(), 'code');
    $this->assertContains('task_scene_binding_ambiguous', $codes);
    $this->assertContains('task_unlock_scene_order_conflict', $codes);
  }

  public function testExplicitChaptersAndScenesDropMatchingLegacyAlias(): void {
    $service = $this->service();
    $payload = $this->ficturePayload([
      'tasks' => [],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'order' => 1,
        'title' => 'One',
      ]],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'order' => 1,
        'title' => 'One',
        'summary' => 'One scene.',
      ]],
      'journal_entries' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'order' => 1,
        'title' => 'One',
        'summary' => 'One scene.',
      ]],
    ]);
    $migrated = $this->migrate($service, $payload);
    $this->assertArrayNotHasKey('journal_entries', $migrated['process_flow']);
    $this->assertCount(1, $migrated['process_flow']['scenes']);
    $this->assertSame('journal-model-v1', $migrated['schema_version']);
    $this->assertSchemaValid($migrated);
  }

  public function testConflictingExplicitAndLegacyRowsThrowFindings(): void {
    $service = $this->service();
    $payload = $this->ficturePayload([
      'tasks' => [],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'order' => 1,
        'title' => 'One',
      ]],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'order' => 1,
        'title' => 'New title',
        'summary' => 'One scene.',
      ]],
      'journal_entries' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'order' => 1,
        'title' => 'Old title',
        'summary' => 'One scene.',
      ]],
    ]);
    try {
      $this->migrate($service, $payload);
      $this->fail('Expected migration conflict.');
    }
    catch (StorylineQuestModelMigrationException $exception) {
      $codes = array_column($exception->getFindings(), 'code');
      $this->assertContains('quest_migration_chapters_scenes_conflict', $codes);
    }
  }

  public function testDefaultTriggersFollowMigratedOrderNotLegacyRowSequence(): void {
    $service = $this->service();
    $migrated = $this->migrate($service, $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [
        [
          'scene_id' => 'scene-late',
          'order' => 2,
          'title' => 'Late',
          'summary' => 'Late scene.',
        ],
        [
          'scene_id' => 'scene-early',
          'order' => 1,
          'title' => 'Early',
          'summary' => 'Early scene.',
        ],
      ],
    ]));
    $scenes = $migrated['process_flow']['scenes'];
    $this->assertSame(['scene-early', 'scene-late'], array_column($scenes, 'scene_id'));
    $this->assertSame('storyline_entry', $scenes[0]['trigger']['type']);
    $this->assertSame('previous_scene_complete', $scenes[1]['trigger']['type']);
    $this->assertSchemaValid($migrated);
  }

  public function testJournalModelV1LegacyOnlyPayloadMigratesAndIsIdempotent(): void {
    $service = $this->service();
    $payload = $this->ficturePayload([
      'tasks' => [],
      'journal_entries' => [[
        'scene_id' => 'scene-one',
        'title' => 'One',
        'summary' => 'One scene.',
      ]],
    ]);
    $payload['schema_version'] = 'journal-model-v1';
    $migrated = $this->migrate($service, $payload);
    $this->assertArrayNotHasKey('journal_entries', $migrated['process_flow']);
    $this->assertSame(['scene-one'], array_column($migrated['process_flow']['scenes'], 'scene_id'));
    $this->assertSame('journal-model-v1', $migrated['schema_version']);
    $this->assertSchemaValid($migrated);
    $this->assertSame(json_encode($migrated), json_encode($this->migrate($service, $migrated)));
  }

}
