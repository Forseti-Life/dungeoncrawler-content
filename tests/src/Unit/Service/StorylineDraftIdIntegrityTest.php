<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\StorylineDraftIdIntegrityService;
use Drupal\Tests\UnitTestCase;

/**
 * Covers draft identifier validation, rewriting, orphan scans, tombstones.
 *
 * @group dungeoncrawler_content
 * @group quest_subsystem
 */
class StorylineDraftIdIntegrityTest extends UnitTestCase {

  private function service(): StorylineDraftIdIntegrityService {
    $seed = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/reserved_ids.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $catalog = $this->getMockBuilder(CanonicalCatalogService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['entries'])
      ->getMock();
    $catalog->method('entries')->willReturnCallback(
      static fn(string $set_key): array => $set_key === CanonicalCatalogService::SET_RESERVED_IDS
        ? array_map(static fn(array $entry): array => [
          'entry_key' => $entry['entry_key'],
          'payload' => $entry['payload'],
        ], $seed['entries'])
        : [],
    );
    return new StorylineDraftIdIntegrityService($catalog);
  }

  private function payload(): array {
    return [
      'metadata' => ['tombstones' => []],
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'task-rock',
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-hall',
          'status' => 'available',
          'goal' => [
            'goal_id' => 'task-rock-goal',
            'text' => 'Recover the stone.',
            'completion' => 'any_approach',
          ],
          'approaches' => [[
            'approach_id' => 'approach-search',
            'label' => 'Search',
            'visibility' => 'known',
            'outcome_label' => 'Found it.',
            'objective_ids' => ['objective-rock'],
            'target_task_id' => 'task-return',
            'target_scene_id' => 'scene-hall',
          ]],
          'unlocks_after' => ['task-rock'],
          'unlocks_to' => 'task-return',
        ], [
          'task_id' => 'task-return',
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-hall',
          'status' => 'available',
          'goal' => [
            'goal_id' => 'task-return-goal',
            'text' => 'Return the stone.',
            'completion' => 'any_approach',
          ],
          'approaches' => [],
        ]],
        'objectives' => [[
          'objective_id' => 'objective-rock',
          'task_id' => 'task-rock',
          'description' => 'Pick up the stone.',
        ]],
        'branch_choices' => [[
          'decision_id' => 'decision-gate',
          'choice_id' => 'choice-enter',
          'source_task_id' => 'task-rock',
          'target_task_id' => 'task-return',
          'target_scene_id' => 'scene-hall',
          'approach_id' => 'approach-search',
          'trigger' => [
            'type' => 'objective_result',
            'condition' => 'Objective completes.',
            'source_id' => 'objective-rock',
            'when' => [
              'subject_type' => 'task',
              'subject_id' => 'task-rock',
              'measure' => 'completed',
            ],
          ],
          'effects' => [
            'storyline' => [[
              'target_type' => 'task',
              'target_id' => 'task-return',
              'operation' => 'unlock',
            ]],
          ],
        ]],
        'journal_entries' => [[
          'scene_id' => 'scene-hall',
          'chapter_id' => 'chapter-one',
          'foreshadows_scene_id' => 'scene-hall',
        ]],
      ],
      'objects' => [
        'items' => [
          'generation_specs' => [[
            'item_id' => 'item-stone',
            'quest_id' => 'task-rock',
          ]],
        ],
      ],
    ];
  }

  public function testValidDraftHasNoFindings(): void {
    $this->assertSame([], $this->service()->findings($this->payload()));
  }

  public function testMalformedAndReservedIdentifiersCarrySuggestions(): void {
    $payload = $this->payload();
    $payload['process_flow']['tasks'][0]['task_id'] = 'available';
    $payload['process_flow']['objectives'][0]['objective_id'] = 'Bad_ID';
    $findings = $this->service()->findings($payload);
    $by_code = [];
    foreach ($findings as $finding) {
      $by_code[$finding['code']][] = $finding;
    }
    $this->assertSame('task-available', $by_code['draft_id_reserved_word'][0]['suggestion']);
    $reserved = $by_code['draft_id_reserved_word'][0];
    $this->assertSame('/process_flow/tasks/0/task_id', $reserved['path']);
    $this->assertStringContainsString('task-available', $reserved['message']);
    $this->assertSame('draft_id_malformed', $by_code['draft_id_malformed'][0]['code']);
    $this->assertSame('objective', $by_code['draft_id_malformed'][0]['entity_type']);
  }

  public function testDuplicateIdentifiersAreReportedOnce(): void {
    $payload = $this->payload();
    $payload['process_flow']['tasks'][1]['task_id'] = 'task-rock';
    $findings = $this->service()->findings($payload);
    $duplicates = array_values(array_filter(
      $findings,
      static fn(array $finding): bool => $finding['code'] === 'draft_id_duplicate',
    ));
    $this->assertCount(1, $duplicates);
    $this->assertSame('task', $duplicates[0]['entity_type']);
    $this->assertSame('task-rock', $duplicates[0]['entity_id']);
  }

  public function testOrphanReferencesAcrossStoryGraphAreReported(): void {
    $payload = $this->payload();
    $payload['process_flow']['tasks'][0]['unlocks_after'] = ['task-rock', 'task-ghost'];
    $payload['process_flow']['branch_choices'][0]['effects']['storyline'][0]['target_id'] = 'task-missing';
    $payload['process_flow']['branch_choices'][0]['trigger']['when']['subject_id'] = 'task-faded';
    $payload['objects']['items']['generation_specs'][0]['quest_id'] = 'task-nope';
    $paths = [];
    foreach ($this->service()->findings($payload) as $finding) {
      if ($finding['code'] === 'orphan_reference') {
        $paths[] = $finding['path'];
      }
    }
    sort($paths);
    $this->assertSame([
      '/objects/items/generation_specs/0/quest_id',
      '/process_flow/branch_choices/0/effects/storyline/0/target_id',
      '/process_flow/branch_choices/0/trigger/when/subject_id',
      '/process_flow/tasks/0/unlocks_after/1',
    ], $paths);
  }

  public function testTombstonesPreventIdentifierReuse(): void {
    $service = $this->service();
    $payload = $service->addTombstone($this->payload(), 'task', 'task-old');
    $this->assertSame($payload, $service->addTombstone($payload, 'task', 'task-old'));
    $this->assertSame([['kind' => 'task', 'id' => 'task-old']], $service->tombstones($payload));
    $payload['process_flow']['tasks'][1]['task_id'] = 'task-old';
    $codes = array_column($service->findings($payload), 'code');
    $this->assertContains('draft_id_tombstoned', $codes);
  }

  public function testRenameTaskRewritesEveryReferenceInOnePass(): void {
    $service = $this->service();
    $result = $service->renameReferences($this->payload(), 'task', 'task-rock', 'task-stone');
    $payload = $result['payload'];
    $this->assertSame(5, $result['referrers']);
    $this->assertSame(6, $result['references_rewritten']);
    $this->assertSame('task-stone', $payload['process_flow']['tasks'][0]['task_id']);
    $this->assertSame('task-stone', $payload['process_flow']['tasks'][0]['unlocks_after'][0]);
    $this->assertSame('task-stone', $payload['process_flow']['objectives'][0]['task_id']);
    $this->assertSame('task-stone', $payload['process_flow']['branch_choices'][0]['source_task_id']);
    $this->assertSame('task-stone', $payload['process_flow']['branch_choices'][0]['trigger']['when']['subject_id']);
    $this->assertSame('task-stone', $payload['objects']['items']['generation_specs'][0]['quest_id']);
    $this->assertSame('task-return', $payload['process_flow']['branch_choices'][0]['effects']['storyline'][0]['target_id']);
    $this->assertSame([], $service->findings($payload));
  }

  public function testRenameChapterAndGoalAndObjectiveRewritesReferences(): void {
    $service = $this->service();
    $chapter = $service->renameReferences($this->payload(), 'chapter', 'chapter-one', 'chapter-start');
    $this->assertSame([], $service->findings($chapter['payload']));
    $this->assertSame('chapter-start', $chapter['payload']['process_flow']['tasks'][0]['chapter_id']);
    $this->assertSame('chapter-start', $chapter['payload']['process_flow']['journal_entries'][0]['chapter_id']);
    $goal = $service->renameReferences($this->payload(), 'goal', 'task-rock-goal', 'goal-stone');
    $this->assertSame('goal-stone', $goal['payload']['process_flow']['tasks'][0]['goal']['goal_id']);
    $objective = $service->renameReferences($this->payload(), 'objective', 'objective-rock', 'objective-search');
    $this->assertSame('objective-search', $objective['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'][0]);
    $this->assertSame('objective-search', $objective['payload']['process_flow']['branch_choices'][0]['trigger']['source_id']);
    $this->assertSame([], $service->findings($objective['payload']));
  }

  public function testReferrersExcludeIdentityDeclaration(): void {
    $referrers = $this->service()->referrers($this->payload(), 'task', 'task-rock');
    $this->assertNotContains('/process_flow/tasks/0/task_id', $referrers);
    $this->assertContains('/process_flow/objectives/0/task_id', $referrers);
    $this->assertContains('/process_flow/tasks/0/unlocks_after/0', $referrers);
  }

  public function testUnknownKindFailsLoudly(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('storyline_draft_id_kind_invalid:room');
    $this->service()->renameReferences($this->payload(), 'room', 'a', 'b');
  }

  public function testRenameToSameIdentifierIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('storyline_draft_id_rename_noop');
    $this->service()->renameReferences($this->payload(), 'task', 'task-rock', 'task-rock');
  }

}
