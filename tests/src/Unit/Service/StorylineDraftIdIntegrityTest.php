<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineDraftIdIntegrityService;
use Drupal\dungeoncrawler_content\Exception\StorylineDraftValidationException;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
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
        'scenes' => [[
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

  private function itemPayload(): array {
    $payload = $this->payload();
    $payload['schema_version'] = 'journal-model-v1';
    $payload['metadata']['publication_pins'] = [['kind' => 'item', 'id' => 'item-stone']];
    $payload['objects']['items']['generation_specs'][0] = [
      'item_id' => 'item-stone',
      'purpose' => 'Quest stone.',
      'quest_id' => 'task-rock',
      'scene_id' => 'scene-hall',
      'chapter_id' => 'chapter-one',
      'prerequisite_ids' => ['item-seed'],
    ];
    $payload['objects']['items']['generation_specs'][] = [
      'item_id' => 'item-seed',
      'purpose' => 'Seed item.',
      'prerequisite_ids' => 'item-stone',
    ];
    $payload['process_flow']['objectives'][0]['type'] = 'collect';
    $payload['process_flow']['objectives'][0]['item'] = 'item-stone';
    $payload['process_flow']['tasks'][0]['approaches'][0]['rewards'] = [
      'items' => [
        'item-stone',
        ['item_id' => 'item-stone', 'quantity' => 2],
      ],
    ];
    return $payload;
  }

  private function conflictPayload(): array {
    return [
      'metadata' => ['tombstones' => []],
      'process_flow' => [
        'scenes' => [
          ['scene_id' => 'scene-a'],
          ['scene_id' => 'scene-b'],
        ],
        'conflicts' => [
          [
            'conflict_id' => 'conflict-one',
            'title' => 'The gate',
            'introduced_scene_id' => 'scene-a',
            'escalation_scene_ids' => 'scene-a',
            'resolved_scene_id' => 'scene-b',
            'resolved_scene_ids' => ['scene-a', 'scene-b'],
            'open_thread_scene_ids' => ['scene-a'],
            'status' => 'active',
          ],
          [
            'conflict_id' => 'conflict-two',
            'title' => 'The rift',
            'introduced_scene_id' => 'scene-a',
            'escalation_scene_ids' => ['scene-a', 'scene-b'],
            'status' => 'branching',
          ],
        ],
      ],
      'objects' => [],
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

  public function testConflictSceneReferencesAreCheckedAndListedAsReferrers(): void {
    $service = $this->service();
    $payload = $this->conflictPayload();
    $this->assertSame([], $service->findings($payload));
    $referrers_a = $service->referrers($payload, 'scene', 'scene-a');
    sort($referrers_a);
    $this->assertSame([
      '/process_flow/conflicts/0/escalation_scene_ids',
      '/process_flow/conflicts/0/introduced_scene_id',
      '/process_flow/conflicts/0/open_thread_scene_ids/0',
      '/process_flow/conflicts/0/resolved_scene_ids/0',
      '/process_flow/conflicts/1/escalation_scene_ids/0',
      '/process_flow/conflicts/1/introduced_scene_id',
    ], $referrers_a);
    $referrers_b = $service->referrers($payload, 'scene', 'scene-b');
    sort($referrers_b);
    $this->assertSame([
      '/process_flow/conflicts/0/resolved_scene_id',
      '/process_flow/conflicts/0/resolved_scene_ids/1',
      '/process_flow/conflicts/1/escalation_scene_ids/1',
    ], $referrers_b);

    $payload['process_flow']['conflicts'][0]['escalation_scene_ids'] = 'scene-missing-scalar';
    $payload['process_flow']['conflicts'][0]['resolved_scene_id'] = 'scene-missing-resolved';
    $payload['process_flow']['conflicts'][0]['resolved_scene_ids'] = ['scene-a', 'scene-missing-list'];
    $payload['process_flow']['conflicts'][0]['open_thread_scene_ids'] = ['scene-missing-open'];
    $payload['process_flow']['conflicts'][1]['introduced_scene_id'] = 'scene-missing-intro';
    $payload['process_flow']['conflicts'][1]['escalation_scene_ids'] = ['scene-a', 'scene-missing-array'];
    $orphans = [];
    foreach ($service->findings($payload) as $finding) {
      if ($finding['code'] === 'orphan_reference' && $finding['entity_type'] === 'scene') {
        $orphans[$finding['entity_id']][] = $finding['path'];
      }
    }
    foreach ($orphans as &$paths) {
      sort($paths);
    }
    unset($paths);
    ksort($orphans);
    $this->assertSame([
      'scene-missing-array' => ['/process_flow/conflicts/1/escalation_scene_ids/1'],
      'scene-missing-intro' => ['/process_flow/conflicts/1/introduced_scene_id'],
      'scene-missing-list' => ['/process_flow/conflicts/0/resolved_scene_ids/1'],
      'scene-missing-open' => ['/process_flow/conflicts/0/open_thread_scene_ids/0'],
      'scene-missing-resolved' => ['/process_flow/conflicts/0/resolved_scene_id'],
      'scene-missing-scalar' => ['/process_flow/conflicts/0/escalation_scene_ids'],
    ], $orphans);
  }

  public function testRenameSceneRewritesConflictReferences(): void {
    $service = $this->service();
    $result = $service->renameReferences($this->conflictPayload(), 'scene', 'scene-a', 'scene-c');
    $this->assertSame(6, $result['referrers']);
    $this->assertSame(7, $result['references_rewritten']);
    $payload = $result['payload'];
    $this->assertSame('scene-c', $payload['process_flow']['scenes'][0]['scene_id']);
    $this->assertSame('scene-b', $payload['process_flow']['scenes'][1]['scene_id']);
    $this->assertSame('scene-c', $payload['process_flow']['conflicts'][0]['introduced_scene_id']);
    $this->assertSame('scene-c', $payload['process_flow']['conflicts'][0]['escalation_scene_ids']);
    $this->assertSame(['scene-c', 'scene-b'], $payload['process_flow']['conflicts'][0]['resolved_scene_ids']);
    $this->assertSame(['scene-c'], $payload['process_flow']['conflicts'][0]['open_thread_scene_ids']);
    $this->assertSame('scene-b', $payload['process_flow']['conflicts'][0]['resolved_scene_id']);
    $this->assertSame('scene-c', $payload['process_flow']['conflicts'][1]['introduced_scene_id']);
    $this->assertSame(['scene-c', 'scene-b'], $payload['process_flow']['conflicts'][1]['escalation_scene_ids']);
    $this->assertSame([], $service->findings($payload));
  }

  public function testRemovingSceneClearsConflictReferences(): void {
    $service = $this->service();
    $kept = $service->removeReferences($this->conflictPayload(), 'scene', 'scene-a');
    $this->assertTrue($service->identityExists($kept, 'scene', 'scene-a'));
    $this->assertSame([], $service->referrers($kept, 'scene', 'scene-a'));
    $this->assertSame('', $kept['process_flow']['conflicts'][0]['introduced_scene_id']);
    $this->assertSame('', $kept['process_flow']['conflicts'][0]['escalation_scene_ids']);
    $this->assertSame(['scene-b'], $kept['process_flow']['conflicts'][0]['resolved_scene_ids']);
    $this->assertSame([], $kept['process_flow']['conflicts'][0]['open_thread_scene_ids']);
    $this->assertSame(['scene-b'], $kept['process_flow']['conflicts'][1]['escalation_scene_ids']);
    $this->assertSame([
      '/process_flow/conflicts/0/resolved_scene_id',
      '/process_flow/conflicts/0/resolved_scene_ids/0',
      '/process_flow/conflicts/1/escalation_scene_ids/0',
    ], $service->referrers($kept, 'scene', 'scene-b'));
    foreach ($service->findings($kept) as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }

    $deleted = $service->removeIdentity($kept, 'scene', 'scene-a');
    $this->assertFalse($service->identityExists($deleted, 'scene', 'scene-a'));
    $this->assertSame([], $service->referrers($deleted, 'scene', 'scene-a'));
    $this->assertSame([
      '/process_flow/conflicts/0/resolved_scene_id',
      '/process_flow/conflicts/0/resolved_scene_ids/0',
      '/process_flow/conflicts/1/escalation_scene_ids/0',
    ], $service->referrers($deleted, 'scene', 'scene-b'));
    foreach ($service->findings($deleted) as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }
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
    $this->assertSame('chapter-start', $chapter['payload']['process_flow']['scenes'][0]['chapter_id']);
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

  public function testIdentityExistsDetectsEveryKind(): void {
    $service = $this->service();
    $payload = $this->payload();
    foreach ([
      ['task', 'task-rock'],
      ['goal', 'task-rock-goal'],
      ['approach', 'approach-search'],
      ['objective', 'objective-rock'],
      ['decision', 'decision-gate'],
      ['choice', 'choice-enter'],
      ['scene', 'scene-hall'],
      ['chapter', 'chapter-one'],
      ['item', 'item-stone'],
    ] as [$kind, $id]) {
      $this->assertTrue(
        $service->identityExists($payload, $kind, $id),
        $kind . ':' . $id,
      );
    }
    $this->assertFalse($service->identityExists($payload, 'task', 'task-ghost'));
  }

  public function testRemoveIdentityDropsRowAndDanglingReferences(): void {
    $service = $this->service();
    $payload = $service->removeIdentity($this->payload(), 'task', 'task-rock');
    $remaining = array_column($payload['process_flow']['tasks'], 'task_id');
    $this->assertSame(['task-return'], $remaining);
    $this->assertSame('', $payload['process_flow']['objectives'][0]['task_id']);
    $this->assertSame('', $payload['process_flow']['branch_choices'][0]['source_task_id']);
    $this->assertSame('', $payload['process_flow']['branch_choices'][0]['trigger']['when']['subject_id']);
    $this->assertSame('', $payload['objects']['items']['generation_specs'][0]['quest_id']);
    foreach ($service->findings($payload) as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }
  }

  public function testRemoveIdentityCoversGoalApproachObjectiveDecisionChoiceAndScene(): void {
    $service = $this->service();
    $goal = $service->removeIdentity($this->payload(), 'goal', 'task-rock-goal');
    $this->assertArrayNotHasKey('goal', $goal['process_flow']['tasks'][0]);
    $approach = $service->removeIdentity($this->payload(), 'approach', 'approach-search');
    $this->assertSame([], $approach['process_flow']['tasks'][0]['approaches']);
    $this->assertSame('', $approach['process_flow']['branch_choices'][0]['approach_id']);
    $objective = $service->removeIdentity($this->payload(), 'objective', 'objective-rock');
    $this->assertSame([], $objective['process_flow']['objectives']);
    $this->assertSame('', $objective['process_flow']['branch_choices'][0]['trigger']['source_id']);
    $decision = $service->removeIdentity($this->payload(), 'decision', 'decision-gate');
    $this->assertSame([], $decision['process_flow']['branch_choices']);
    $scene = $service->removeIdentity($this->payload(), 'scene', 'scene-hall');
    $this->assertSame([], $scene['process_flow']['scenes']);
    $this->assertSame('', $scene['process_flow']['tasks'][0]['scene_id']);
  }

  public function testRemoveIdentityForChapterClearsChapterReferences(): void {
    $payload = $this->service()->removeIdentity(
      $this->payload(),
      'chapter',
      'chapter-one',
    );
    $this->assertSame('', $payload['process_flow']['tasks'][0]['chapter_id']);
    $this->assertSame('', $payload['process_flow']['scenes'][0]['chapter_id']);
    $this->assertFalse($this->service()->identityExists($payload, 'chapter', 'chapter-one'));
  }

  public function testRemoveReferencesKeepsIdentityAndOrphanFindingAppears(): void {
    $service = $this->service();
    $payload = $service->removeReferences($this->payload(), 'task', 'task-rock');
    $this->assertTrue($service->identityExists($payload, 'task', 'task-rock'));
    $this->assertSame('task-rock', $payload['process_flow']['tasks'][0]['task_id']);
    $this->assertSame([], $payload['process_flow']['tasks'][0]['unlocks_after']);
    $this->assertSame('', $payload['process_flow']['objectives'][0]['task_id']);
    $this->assertSame('', $payload['process_flow']['branch_choices'][0]['source_task_id']);
    $this->assertSame('', $payload['objects']['items']['generation_specs'][0]['quest_id']);
    $this->assertSame([], $service->referrers($payload, 'task', 'task-rock'));
  }

  private function draft(array $payload = []): array {
    return [
      'draft_id' => 'draft-test',
      'status' => 'editing',
      'revision' => 3,
      'payload' => $payload !== [] ? $payload : $this->payload(),
    ];
  }

  private function authoringService(?StorylineDraftIdIntegrityService $integrity, array $draft): StorylineAuthoringDraftService {
    return new class(
      $integrity,
      $draft,
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    ) extends StorylineAuthoringDraftService {
      public array $draft;
      public int $saves = 0;

      public function __construct(
        ?StorylineDraftIdIntegrityService $integrity,
        array $draft,
        Connection $database,
        StorylineManagerService $manager,
        AccountProxyInterface $user,
        UuidInterface $uuid,
        TimeInterface $time,
      ) {
        $this->draft = $draft;
        parent::__construct($database, $manager, $user, $uuid, $time, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, $integrity);
      }

      public function getDraft(string $draft_id): array {
        return $this->draft;
      }

      public function saveDraft(string $draft_id, int $expected_revision, array $payload): array {
        $this->saves++;
        $this->draft['revision'] = (int) $this->draft['revision'] + 1;
        $this->draft['payload'] = $payload;
        return $this->draft;
      }

      public function idStage(array $payload): array {
        return $this->idIntegrityStage($payload);
      }

      public static function blocking(string $stage_key, string $profile, array $stages): bool {
        return self::stageIsBlocking($stage_key, $profile, $stages);
      }
    };
  }

  public function testRenameDraftIdentifierRewritesAllReferrersAndSaves(): void {
    $service = $this->service();
    $authoring = $this->authoringService($service, $this->draft());
    $result = $authoring->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'task-boulder');
    $this->assertSame(1, $authoring->saves);
    $this->assertSame(4, $result['draft']['revision']);
    $this->assertSame(['kind' => 'task', 'old_id' => 'task-rock', 'new_id' => 'task-boulder'], $result['renamed']);
    $this->assertGreaterThan(0, $result['referrers']);
    $this->assertGreaterThanOrEqual($result['referrers'], $result['references_rewritten']);
    $payload = $result['draft']['payload'];
    $this->assertTrue($service->identityExists($payload, 'task', 'task-boulder'));
    $this->assertFalse($service->identityExists($payload, 'task', 'task-rock'));
    $this->assertSame('task-boulder', $payload['process_flow']['tasks'][0]['task_id']);
    $this->assertSame('task-boulder', $payload['process_flow']['objectives'][0]['task_id']);
    $this->assertSame('task-boulder', $payload['process_flow']['branch_choices'][0]['source_task_id']);
    $this->assertSame('task-boulder', $payload['objects']['items']['generation_specs'][0]['quest_id']);
    $this->assertSame([], $service->referrers($payload, 'task', 'task-rock'));
  }

  public function testRenameDraftIdentifierAcceptsStaleRevision(): void {
    $service = $this->service();
    $authoring = $this->authoringService($service, $this->draft());
    $result = $authoring->renameDraftIdentifier('draft-test', 2, 'task', 'task-rock', 'task-boulder');
    $this->assertSame(1, $authoring->saves);
    $this->assertSame(4, $result['draft']['revision']);
    $this->assertSame('task-boulder', $result['draft']['payload']['process_flow']['tasks'][0]['task_id']);
  }

  public function testRenameDraftIdentifierRejectsInvalidDuplicateTombstonedMissing(): void {
    $integrity = $this->service();
    $expect = function (callable $call, string $message, array $codes = []) {
      try {
        $call();
        $this->fail('Expected exception: ' . $message);
      }
      catch (StorylineDraftValidationException $exception) {
        if ($codes !== []) {
          $found = array_column($exception->getFindings(), 'code');
          foreach ($codes as $code) {
            $this->assertContains($code, $found);
          }
        }
      }
      catch (\Throwable $exception) {
        $this->assertSame($message, $exception->getMessage());
      }
    };
    $reserved = $this->authoringService($integrity, $this->draft());
    $expect(fn() => $reserved->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'available'), 'storyline_draft_identifier_invalid', ['draft_id_reserved_word']);
    $this->assertSame(0, $reserved->saves);

    $malformed = $this->authoringService($integrity, $this->draft());
    $expect(fn() => $malformed->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'Bad_ID'), 'storyline_draft_identifier_invalid', ['draft_id_malformed']);
    $this->assertSame(0, $malformed->saves);

    $duplicate = $this->authoringService($integrity, $this->draft());
    $expect(fn() => $duplicate->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'task-return'), 'storyline_draft_identifier_duplicate');
    $this->assertSame(0, $duplicate->saves);

    $tombstoned_payload = $this->payload();
    $tombstoned_payload['metadata']['tombstones'][] = ['kind' => 'task', 'id' => 'task-old'];
    $tombstoned = $this->authoringService($integrity, $this->draft($tombstoned_payload));
    $expect(fn() => $tombstoned->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'task-old'), 'storyline_draft_identifier_invalid', ['draft_id_tombstoned']);

    $missing = $this->authoringService($integrity, $this->draft());
    $expect(fn() => $missing->renameDraftIdentifier('draft-test', 3, 'task', 'task-ghost', 'task-boulder'), 'storyline_draft_identifier_missing');

    $published = $this->draft();
    $published['status'] = 'published';
    $locked = $this->authoringService($integrity, $published);
    $expect(fn() => $locked->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'task-boulder'), 'storyline_draft_not_editable');

    $no_service = $this->authoringService(NULL, $this->draft());
    $expect(fn() => $no_service->renameDraftIdentifier('draft-test', 3, 'task', 'task-rock', 'task-boulder'), 'storyline_draft_id_integrity_unavailable');
  }

  public function testDeleteUnreferencedTaskTombstonesTaskAndNestedIdentities(): void {
    $service = $this->service();
    $payload = $this->payload();
    $payload['process_flow']['tasks'][] = [
      'task_id' => 'task-orphan',
      'goal' => ['goal_id' => 'task-orphan-goal'],
      'approaches' => [['approach_id' => 'approach-orphan']],
    ];
    $authoring = $this->authoringService($service, $this->draft($payload));
    $result = $authoring->resolveDraftIdentityRemoval('draft-test', 3, 'task', 'task-orphan');
    $this->assertSame(1, $authoring->saves);
    $this->assertSame(['kind' => 'task', 'id' => 'task-orphan', 'mode' => 'delete'], $result['removed']);
    $this->assertSame(0, $result['referrers_unlinked']);
    $saved = $result['draft']['payload'];
    $this->assertFalse($service->identityExists($saved, 'task', 'task-orphan'));
    $tombstones = array_map(
      static fn(array $row): string => $row['kind'] . ':' . $row['id'],
      $result['tombstones'],
    );
    $this->assertContains('task:task-orphan', $tombstones);
    $this->assertContains('goal:task-orphan-goal', $tombstones);
    $this->assertContains('approach:approach-orphan', $tombstones);
  }

  public function testDeleteReferencedTaskRequiresResolutionAndHonorsModes(): void {
    $integrity = $this->service();
    $blocked = $this->authoringService($integrity, $this->draft());
    try {
      $blocked->resolveDraftIdentityRemoval('draft-test', 3, 'task', 'task-rock');
      $this->fail('Expected delete resolution requirement.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_draft_delete_requires_unlink_resolution', $exception->getMessage());
    }
    $this->assertSame(0, $blocked->saves);

    $keep = $this->authoringService($integrity, $this->draft());
    $kept = $keep->resolveDraftIdentityRemoval('draft-test', 3, 'task', 'task-rock', 'unlink_and_keep');
    $this->assertSame(1, $keep->saves);
    $this->assertGreaterThan(0, $kept['referrers_unlinked']);
    $this->assertTrue($integrity->identityExists($kept['draft']['payload'], 'task', 'task-rock'));
    $this->assertSame([], $integrity->referrers($kept['draft']['payload'], 'task', 'task-rock'));
    $this->assertSame([], $integrity->tombstones($kept['draft']['payload']));

    $delete = $this->authoringService($integrity, $this->draft());
    $deleted = $delete->resolveDraftIdentityRemoval('draft-test', 3, 'task', 'task-rock', 'unlink_and_delete');
    $this->assertSame(1, $delete->saves);
    $this->assertSame('unlink_and_delete', $deleted['removed']['mode']);
    $saved = $deleted['draft']['payload'];
    $this->assertFalse($integrity->identityExists($saved, 'task', 'task-rock'));
    $this->assertSame([], $integrity->referrers($saved, 'task', 'task-rock'));
    $tombstones = array_map(
      static fn(array $row): string => $row['kind'] . ':' . $row['id'],
      $deleted['tombstones'],
    );
    $this->assertContains('task:task-rock', $tombstones);
    $this->assertContains('goal:task-rock-goal', $tombstones);
    $this->assertContains('approach:approach-search', $tombstones);
    foreach ($deleted['findings'] as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }

    $reuse = $this->authoringService($integrity, $deleted['draft']);
    try {
      $reuse->renameDraftIdentifier('draft-test', 4, 'task', 'task-return', 'task-rock');
      $this->fail('Expected tombstone reuse rejection.');
    }
    catch (StorylineDraftValidationException $exception) {
      $this->assertContains('draft_id_tombstoned', array_column($exception->getFindings(), 'code'));
    }

    $invalid = $this->authoringService($integrity, $this->draft());
    try {
      $invalid->resolveDraftIdentityRemoval('draft-test', 3, 'task', 'task-rock', 'explode');
      $this->fail('Expected invalid mode rejection.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_draft_removal_mode_invalid', $exception->getMessage());
    }
  }

  public function testIdIntegrityStageAndPublicationBlockingContract(): void {
    $integrity = $this->service();
    $clean = $this->authoringService($integrity, $this->draft());
    $stage = $clean->idStage($this->payload());
    $this->assertTrue($stage['valid']);
    $this->assertSame([], $stage['findings']);

    $dirty_payload = $this->payload();
    $dirty_payload['process_flow']['tasks'][0]['task_id'] = 'available';
    $dirty = $this->authoringService($integrity, $this->draft($dirty_payload));
    $dirty_stage = $dirty->idStage($dirty_payload);
    $this->assertFalse($dirty_stage['valid']);
    $this->assertNotEmpty($dirty_stage['errors']);
    $this->assertContains('draft_id_reserved_word', array_column($dirty_stage['findings'], 'code'));

    $skipped = $this->authoringService(NULL, $this->draft());
    $this->assertTrue($skipped->idStage($dirty_payload)['valid']);

    $blocking = get_class($clean)::blocking(...);
    $this->assertFalse($blocking('id_integrity', 'editing', []));
    $this->assertTrue($blocking('id_integrity', 'publication', []));
    $this->assertTrue($blocking('schema', 'editing', []));
    $this->assertFalse($blocking('definition_completeness', 'editing', []));
    $this->assertFalse($blocking('definition_completeness', 'publication', []));
    $this->assertTrue($blocking('definition_completeness', 'publication', ['definition_completeness' => []]));

    $routes = (new \ReflectionClass(StorylineAuthoringDraftService::class))
      ->getConstant('STAGE_FIX_ROUTES');
    $this->assertSame('draft_operation', $routes['id_integrity']);
    $finding_routes = (new \ReflectionClass(StorylineAuthoringDraftService::class))
      ->getConstant('FINDING_FIX_ROUTES');
    foreach (['draft_id_malformed', 'draft_id_reserved_word', 'draft_id_tombstoned', 'draft_id_duplicate', 'orphan_reference'] as $code) {
      $this->assertSame('draft_operation', $finding_routes[$code]);
    }
  }

  public function testItemReferencesResolveAcrossObjectivesRewardsAndPrerequisites(): void {
    $service = $this->service();
    $payload = $this->itemPayload();
    $this->assertSame([], $service->findings($payload));
    $this->assertTrue($service->identityExists($payload, 'item', 'item-stone'));
    $this->assertTrue($service->identityExists($payload, 'item', 'item-seed'));
    $referrers = $service->referrers($payload, 'item', 'item-stone');
    sort($referrers);
    $this->assertSame([
      '/objects/items/generation_specs/1/prerequisite_ids',
      '/process_flow/objectives/0/item',
      '/process_flow/tasks/0/approaches/0/rewards/items/0',
      '/process_flow/tasks/0/approaches/0/rewards/items/1/item_id',
    ], $referrers);
    $this->assertContains(
      '/objects/items/generation_specs/0/quest_id',
      $service->referrers($payload, 'task', 'task-rock'),
    );
  }

  public function testUnknownItemReferencesReportExactOrphans(): void {
    $service = $this->service();
    $payload = $this->itemPayload();
    $payload['objects']['items']['generation_specs'][1]['prerequisite_ids'] = 'item-ghost';
    $payload['process_flow']['objectives'][0]['item'] = 'item-missing';
    $payload['process_flow']['tasks'][0]['approaches'][0]['rewards']['items'] = [
      'item-lost',
      ['item_id' => 'item-gone', 'quantity' => 1],
    ];
    $expected = [
      '/objects/items/generation_specs/1/prerequisite_ids' => 'item-ghost',
      '/process_flow/objectives/0/item' => 'item-missing',
      '/process_flow/tasks/0/approaches/0/rewards/items/0' => 'item-lost',
      '/process_flow/tasks/0/approaches/0/rewards/items/1/item_id' => 'item-gone',
    ];
    $orphans = [];
    foreach ($service->findings($payload) as $finding) {
      if ($finding['code'] === 'orphan_reference') {
        $orphans[$finding['path']] = $finding;
      }
    }
    ksort($orphans);
    ksort($expected);
    $this->assertSame(array_keys($expected), array_keys($orphans));
    foreach ($expected as $path => $orphan_id) {
      $finding = $orphans[$path];
      $this->assertSame('error', $finding['severity']);
      $this->assertSame('item', $finding['entity_type']);
      $this->assertSame($orphan_id, $finding['entity_id']);
      $this->assertSame(
        sprintf('Reference to item "%s" at %s does not match any item in this draft.', $orphan_id, $path),
        $finding['message'],
      );
    }
  }

  public function testMalformedReservedAndTombstonedItemIdentifiersReportExactFindings(): void {
    $service = $this->service();
    $payload = $this->payload();
    $payload['objects']['items']['generation_specs'][0]['item_id'] = 'Bad_Item';
    $malformed = array_values(array_filter(
      $service->findings($payload),
      static fn(array $finding): bool => $finding['code'] === 'draft_id_malformed',
    ));
    $this->assertCount(1, $malformed);
    $this->assertSame('error', $malformed[0]['severity']);
    $this->assertSame('item', $malformed[0]['entity_type']);
    $this->assertSame('Bad_Item', $malformed[0]['entity_id']);
    $this->assertSame('/objects/items/generation_specs/0/item_id', $malformed[0]['path']);
    $this->assertSame(
      'Identifier "Bad_Item" (item) must be 2-96 lowercase letters, digits, and single hyphens.',
      $malformed[0]['message'],
    );

    $reserved = $service->identifierFindings('item', 'item', $this->itemPayload());
    $this->assertCount(1, $reserved);
    $this->assertSame('error', $reserved[0]['severity']);
    $this->assertSame('draft_id_reserved_word', $reserved[0]['code']);
    $this->assertSame('item', $reserved[0]['entity_type']);
    $this->assertSame('item', $reserved[0]['entity_id']);
    $this->assertSame('item-item', $reserved[0]['suggestion']);
    $this->assertSame('Identifier "item" (item) is a reserved word; use "item-item".', $reserved[0]['message']);

    $tombstoned_payload = $this->payload();
    $tombstoned_payload['metadata']['tombstones'][] = ['kind' => 'item', 'id' => 'item-stone'];
    $tombstoned = array_values(array_filter(
      $service->findings($tombstoned_payload),
      static fn(array $finding): bool => $finding['code'] === 'draft_id_tombstoned',
    ));
    $this->assertCount(1, $tombstoned);
    $this->assertSame('error', $tombstoned[0]['severity']);
    $this->assertSame('item', $tombstoned[0]['entity_type']);
    $this->assertSame('item-stone', $tombstoned[0]['entity_id']);
    $this->assertSame('/objects/items/generation_specs/0/item_id', $tombstoned[0]['path']);
  }

  public function testRemoveIdentityForItemDropsSpecAndDanglingReferences(): void {
    $service = $this->service();
    $payload = $service->removeIdentity($this->itemPayload(), 'item', 'item-stone');
    $this->assertFalse($service->identityExists($payload, 'item', 'item-stone'));
    $this->assertTrue($service->identityExists($payload, 'item', 'item-seed'));
    $this->assertSame(['item-seed'], array_column($payload['objects']['items']['generation_specs'], 'item_id'));
    $this->assertSame('', $payload['objects']['items']['generation_specs'][0]['prerequisite_ids']);
    $this->assertSame('', $payload['process_flow']['objectives'][0]['item']);
    $this->assertSame(
      [['item_id' => '', 'quantity' => 2]],
      $payload['process_flow']['tasks'][0]['approaches'][0]['rewards']['items'],
    );
    $this->assertSame([], $service->referrers($payload, 'item', 'item-stone'));
    $this->assertSame('journal-model-v1', $payload['schema_version']);
    $this->assertSame([['kind' => 'item', 'id' => 'item-stone']], $payload['metadata']['publication_pins']);
    foreach ($service->findings($payload) as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }
  }

  public function testRemoveReferencesForItemKeepsSpecWhileClearingReferences(): void {
    $service = $this->service();
    $payload = $service->removeReferences($this->itemPayload(), 'item', 'item-stone');
    $this->assertTrue($service->identityExists($payload, 'item', 'item-stone'));
    $this->assertSame('item-stone', $payload['objects']['items']['generation_specs'][0]['item_id']);
    $this->assertSame([], $service->referrers($payload, 'item', 'item-stone'));
    $this->assertSame('', $payload['objects']['items']['generation_specs'][1]['prerequisite_ids']);
    $this->assertSame('', $payload['process_flow']['objectives'][0]['item']);
    $this->assertSame(
      [['item_id' => '', 'quantity' => 2]],
      $payload['process_flow']['tasks'][0]['approaches'][0]['rewards']['items'],
    );
    $this->assertSame([], $service->findings($payload));
  }

  public function testRenameItemRewritesAllReferencesAndPreservesPublishedPins(): void {
    $service = $this->service();
    $authoring = $this->authoringService($service, $this->draft($this->itemPayload()));
    $result = $authoring->renameDraftIdentifier('draft-test', 3, 'item', 'item-stone', 'item-moon');
    $this->assertSame(1, $authoring->saves);
    $this->assertSame(4, $result['draft']['revision']);
    $this->assertSame(['kind' => 'item', 'old_id' => 'item-stone', 'new_id' => 'item-moon'], $result['renamed']);
    $this->assertSame(4, $result['referrers']);
    $this->assertSame(5, $result['references_rewritten']);
    $payload = $result['draft']['payload'];
    $this->assertTrue($service->identityExists($payload, 'item', 'item-moon'));
    $this->assertFalse($service->identityExists($payload, 'item', 'item-stone'));
    $this->assertSame('item-moon', $payload['objects']['items']['generation_specs'][0]['item_id']);
    $this->assertSame('item-moon', $payload['objects']['items']['generation_specs'][1]['prerequisite_ids']);
    $this->assertSame('item-moon', $payload['process_flow']['objectives'][0]['item']);
    $this->assertSame(
      ['item-moon', ['item_id' => 'item-moon', 'quantity' => 2]],
      $payload['process_flow']['tasks'][0]['approaches'][0]['rewards']['items'],
    );
    $this->assertSame([], $service->referrers($payload, 'item', 'item-stone'));
    $this->assertTrue($service->identityExists($payload, 'item', 'item-seed'));
    $this->assertSame([], $service->findings($payload));
    $this->assertSame('journal-model-v1', $payload['schema_version']);
    $this->assertSame([['kind' => 'item', 'id' => 'item-stone']], $payload['metadata']['publication_pins']);
  }

  public function testItemRenameRejectsReservedAndMalformedTargets(): void {
    $integrity = $this->service();
    foreach (['item' => 'draft_id_reserved_word', 'Bad_Item' => 'draft_id_malformed'] as $candidate => $code) {
      $authoring = $this->authoringService($integrity, $this->draft($this->itemPayload()));
      try {
        $authoring->renameDraftIdentifier('draft-test', 3, 'item', 'item-stone', $candidate);
        $this->fail('Expected invalid item identifier rejection.');
      }
      catch (StorylineDraftValidationException $exception) {
        $this->assertSame('storyline_draft_identifier_invalid', $exception->getMessage());
        $findings = $exception->getFindings();
        $this->assertContains($code, array_column($findings, 'code'));
        foreach ($findings as $finding) {
          $this->assertSame('item', $finding['entity_type']);
        }
      }
      $this->assertSame(0, $authoring->saves);
    }
  }

  public function testDeleteReferencedItemRequiresResolutionAndHonorsModes(): void {
    $integrity = $this->service();
    $blocked = $this->authoringService($integrity, $this->draft($this->itemPayload()));
    try {
      $blocked->resolveDraftIdentityRemoval('draft-test', 3, 'item', 'item-stone');
      $this->fail('Expected item delete resolution requirement.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_draft_delete_requires_unlink_resolution', $exception->getMessage());
    }
    $this->assertSame(0, $blocked->saves);

    $keep = $this->authoringService($integrity, $this->draft($this->itemPayload()));
    $kept = $keep->resolveDraftIdentityRemoval('draft-test', 3, 'item', 'item-stone', 'unlink_and_keep');
    $this->assertSame(1, $keep->saves);
    $this->assertSame('unlink_and_keep', $kept['removed']['mode']);
    $this->assertSame(4, $kept['referrers_unlinked']);
    $kept_payload = $kept['draft']['payload'];
    $this->assertTrue($integrity->identityExists($kept_payload, 'item', 'item-stone'));
    $this->assertSame([], $integrity->referrers($kept_payload, 'item', 'item-stone'));
    $this->assertSame('', $kept_payload['process_flow']['objectives'][0]['item']);
    $this->assertSame([], $integrity->tombstones($kept_payload));

    $delete = $this->authoringService($integrity, $this->draft($this->itemPayload()));
    $deleted = $delete->resolveDraftIdentityRemoval('draft-test', 3, 'item', 'item-stone', 'unlink_and_delete');
    $this->assertSame(1, $delete->saves);
    $this->assertSame('unlink_and_delete', $deleted['removed']['mode']);
    $this->assertSame(4, $deleted['referrers_unlinked']);
    $saved = $deleted['draft']['payload'];
    $this->assertFalse($integrity->identityExists($saved, 'item', 'item-stone'));
    $this->assertTrue($integrity->identityExists($saved, 'item', 'item-seed'));
    $this->assertSame([], $integrity->referrers($saved, 'item', 'item-stone'));
    $this->assertSame(
      [['kind' => 'item', 'id' => 'item-stone']],
      $deleted['tombstones'],
    );
    foreach ($deleted['findings'] as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }

    $reuse = $this->authoringService($integrity, $deleted['draft']);
    try {
      $reuse->renameDraftIdentifier('draft-test', 4, 'item', 'item-seed', 'item-stone');
      $this->fail('Expected item tombstone reuse rejection.');
    }
    catch (StorylineDraftValidationException $exception) {
      $this->assertContains('draft_id_tombstoned', array_column($exception->getFindings(), 'code'));
    }
    $this->assertSame(0, $reuse->saves);
  }

  public function testRemoveReferencesPreservesEscapedChapterIdentityPaths(): void {
    $service = $this->service();
    $payload = [
      'metadata' => ['tombstones' => []],
      'process_flow' => [
        'weird~section' => [
          'nested/key' => [
            'chapter_id' => 'chapter-escape',
            'scene_id' => 'scene-escape',
          ],
        ],
        'tasks' => [[
          'task_id' => 'task-escape',
          'chapter_id' => 'chapter-escape',
          'goal' => ['goal_id' => 'task-escape-goal'],
          'approaches' => [],
        ]],
        'objectives' => [],
        'branch_choices' => [],
        'scenes' => [['scene_id' => 'scene-escape']],
      ],
      'objects' => [],
    ];
    $this->assertSame(
      ['/process_flow/tasks/0/chapter_id'],
      $service->referrers($payload, 'chapter', 'chapter-escape'),
    );
    $kept = $service->removeReferences($payload, 'chapter', 'chapter-escape');
    $this->assertSame('chapter-escape', $kept['process_flow']['weird~section']['nested/key']['chapter_id']);
    $this->assertSame('scene-escape', $kept['process_flow']['weird~section']['nested/key']['scene_id']);
    $this->assertSame('', $kept['process_flow']['tasks'][0]['chapter_id']);
    $this->assertSame('task-escape', $kept['process_flow']['tasks'][0]['task_id']);
    $this->assertSame('scene-escape', $kept['process_flow']['scenes'][0]['scene_id']);
    foreach ($service->findings($kept) as $finding) {
      $this->assertNotSame('orphan_reference', $finding['code']);
    }
  }

}
