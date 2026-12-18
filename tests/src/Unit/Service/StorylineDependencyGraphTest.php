<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineDependencyResolver;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers typed dependency graph extraction and canonical findings.
 *
 * @group dungeoncrawler_content
 */
class StorylineDependencyGraphTest extends UnitTestCase {

  private StorylineDependencyResolver $resolver;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT COLLATE NOCASE PRIMARY KEY, template_id TEXT COLLATE NOCASE NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $this->resolver = new StorylineDependencyResolver(new StorylinePublicationStorage($database));
  }

  private function draft(array $overrides = []): array {
    return array_replace_recursive([
      'storyline_id' => 'story-1',
      'process_flow' => [
        'chapters' => [['chapter_id' => 'ch-1']],
        'scenes' => [['scene_id' => 'sc-1', 'chapter_id' => 'ch-1', 'room_ids' => ['room-1'], 'character_ids' => ['actor-1']]],
        'tasks' => [['task_id' => 'task-1', 'chapter_id' => 'ch-1', 'scene_id' => 'sc-1']],
        'objectives' => [['objective_id' => 'obj-1', 'task_id' => 'task-1', 'type' => 'explore', 'location_id' => 'room-1']],
        'conflicts' => [],
        'narrative_architecture' => [],
      ],
      'objects' => [
        'actors' => [
          'generation_specs' => [[
            'actor_id' => 'actor-1',
            'chapter_id' => 'ch-1',
            'scene_id' => 'sc-1',
            'location_id' => 'room-1',
            'affiliations' => [['institution_id' => 'inst-1', 'standing' => 'member']],
          ]],
          'relationships' => [['source_actor_id' => 'actor-1', 'target_actor_id' => 'actor-1', 'attitude' => 'friendly']],
        ],
        'institutions' => [
          [
            'institution_id' => 'inst-root',
            'domain' => 'state',
            'name' => 'Empire',
          ],
          [
            'institution_id' => 'inst-1',
            'domain' => 'state',
            'name' => 'Realm',
            'parent_institution_id' => 'inst-root',
            'leader_actor_id' => 'actor-1',
            'seat_id' => 'room-1',
          ],
        ],
        'rooms' => ['generation_specs' => [['room_id' => 'room-1', 'dungeon_id' => 'dist-1', 'chapter_id' => 'ch-1', 'scene_id' => 'sc-1']]],
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'dist-1', 'chapter_id' => 'ch-1', 'entrance_room' => 'room-1']]],
        'items' => ['generation_specs' => []],
      ],
    ], $overrides);
  }

  public function testResolvesTypedGraph(): void {
    // Self relationship is a dangling inverse for test purposes only when target differs.
    $draft = $this->draft();
    $draft['objects']['actors']['generation_specs'][] = ['actor_id' => 'actor-2'];
    $draft['objects']['actors']['relationships'] = [['source_actor_id' => 'actor-1', 'target_actor_id' => 'actor-2', 'attitude' => 'friendly']];
    $graph = $this->resolver->dependencyGraph($draft);
    $this->assertSame(0, $graph['summary']['findings']);
    $this->assertSame(0, $graph['summary']['unresolved_edges']);
    $this->assertGreaterThan(10, $graph['summary']['edges']);
    $types = array_column($graph['nodes'], 'type');
    $this->assertContains('actor', $types);
    $this->assertContains('institution', $types);
    $this->assertContains('district', $types);
    $relations = array_column($graph['edges'], 'relation');
    $this->assertContains('affiliation', $relations);
    $this->assertContains('parent_institution', $relations);
    $this->assertContains('entrance_room', $relations);
  }

  public function testDanglingReferenceProducesOneFinding(): void {
    $draft = $this->draft();
    $draft['objects']['actors']['generation_specs'][0]['affiliations'][] = ['institution_id' => 'inst-missing', 'standing' => 'member'];
    $draft['process_flow']['tasks'][0]['unlocks_after'] = ['task-missing', 'task-missing'];
    $graph = $this->resolver->dependencyGraph($draft);
    $dangling = array_values(array_filter($graph['findings'], static fn(array $f): bool => $f['code'] === 'graph_dangling_reference'));
    $codes = array_column($dangling, 'relation');
    $this->assertContains('affiliation', $codes);
    $this->assertContains('unlocks_after', $codes);
    $this->assertSame(count($dangling), count(array_unique(array_map(static fn(array $f): string => $f['code'] . '|' . $f['path'] . '|' . $f['target_id'], $dangling))));
  }

  public function testParentCycleIsReportedOnce(): void {
    $draft = $this->draft();
    $draft['objects']['institutions'] = [
      ['institution_id' => 'inst-a', 'domain' => 'state', 'name' => 'A', 'parent_institution_id' => 'inst-b'],
      ['institution_id' => 'inst-b', 'domain' => 'state', 'name' => 'B', 'parent_institution_id' => 'inst-a'],
    ];
    $draft['objects']['actors']['generation_specs'][0]['affiliations'] = [];
    $graph = $this->resolver->dependencyGraph($draft);
    $this->assertCount(1, $graph['cycles']);
    $cycle_findings = array_values(array_filter($graph['findings'], static fn(array $f): bool => $f['code'] === 'graph_parent_cycle'));
    $this->assertCount(1, $cycle_findings);
  }

  public function testRoomBackReferenceMismatchFails(): void {
    $draft = $this->draft();
    $draft['objects']['dungeons']['generation_specs'][0]['dungeon_id'] = 'dist-2';
    $this->assertSame('dist-1', $draft['objects']['rooms']['generation_specs'][0]['dungeon_id']);
    $graph = $this->resolver->dependencyGraph($draft);
    $mismatch = array_values(array_filter($graph['findings'], static fn(array $f): bool => $f['code'] === 'graph_inverse_mismatch'));
    $this->assertCount(1, $mismatch);
    $this->assertSame('room-1', $mismatch[0]['object_id']);
    $this->assertSame('dist-2', $mismatch[0]['expected']);
    $this->assertSame('dist-1', $mismatch[0]['actual']);
  }

  public function testDuplicateEdgeIsReported(): void {
    $draft = $this->draft();
    $draft['process_flow']['tasks'][0]['unlocks_after'] = ['task-1'];
    $draft['process_flow']['tasks'][0]['unlocks_after'][] = 'task-1';
    $graph = $this->resolver->dependencyGraph($draft);
    $duplicates = array_values(array_filter($graph['findings'], static fn(array $f): bool => $f['code'] === 'graph_duplicate_edge'));
    $this->assertCount(1, $duplicates);
    $this->assertSame('unlocks_after', $duplicates[0]['relation']);
  }

  public function testSelfStanceIsReported(): void {
    $draft = $this->draft();
    $draft['objects']['institutions'][1]['stances'] = [
      ['toward_institution_id' => 'inst-1', 'stance' => 'rival'],
    ];
    $graph = $this->resolver->dependencyGraph($draft);
    $self = array_values(array_filter($graph['findings'], static fn(array $f): bool => $f['code'] === 'graph_self_stance'));
    $this->assertCount(1, $self);
    $this->assertSame('inst-1', $self[0]['object_id']);
    $this->assertSame('inst-1', $self[0]['target_id']);
    $this->assertSame('institution', $self[0]['object_type']);
  }


  private function buildDraftService(Connection $database): StorylineAuthoringDraftService {
    return new StorylineAuthoringDraftService(
      $database,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    );
  }

  private function draftDatabase(array $payloads): Connection {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT, status TEXT, revision INTEGER, published_template_id TEXT, draft_payload TEXT, updated_at INTEGER)');
    foreach ($payloads as $draft_id => $payload) {
      $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
        'draft_id' => $draft_id,
        'status' => 'editing',
        'revision' => 1,
        'published_template_id' => NULL,
        'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'updated_at' => 100,
      ])->execute();
    }
    return $database;
  }

  public function testServiceReturnsGraphsReferencingSubject(): void {
    $draft = $this->draft();
    $database = $this->draftDatabase(['draft-1' => $draft]);
    $graphs = $this->buildDraftService($database)->dependencyGraphsForSubject('actor', 'actor-1');
    $this->assertCount(1, $graphs);
    $this->assertSame('draft-1', $graphs[0]['draft_id']);
    $this->assertContains(['type' => 'actor', 'id' => 'actor-1', 'key' => 'actor:actor-1'], $graphs[0]['graph']['nodes']);
    $this->assertNotSame([], $graphs[0]['graph']['edges']);
  }

  public function testServiceExcludesUnrelatedDraftsAndSubjects(): void {
    $first = $this->draft();
    $second = $this->draft(['storyline_id' => 'story-2']);
    foreach ($second['process_flow']['scenes'] as &$scene) {
      $scene['scene_id'] = 'sc-2';
      $scene['room_ids'] = ['room-2'];
      $scene['character_ids'] = ['actor-2'];
    }
    unset($scene);
    foreach ($second['process_flow']['tasks'] as &$task) {
      $task['task_id'] = 'task-2';
      $task['scene_id'] = 'sc-2';
    }
    unset($task);
    foreach ($second['process_flow']['objectives'] as &$objective) {
      $objective['objective_id'] = 'obj-2';
      $objective['task_id'] = 'task-2';
      $objective['location_id'] = 'room-2';
    }
    unset($objective);
    foreach ($second['process_flow']['chapters'] as &$chapter) {
      $chapter['chapter_id'] = 'ch-2';
    }
    unset($chapter);
    foreach ($second['process_flow']['scenes'] as &$scene) {
      $scene['chapter_id'] = 'ch-2';
    }
    unset($scene);
    $second['objects']['actors']['generation_specs'] = [[
      'actor_id' => 'actor-2',
      'chapter_id' => 'ch-2',
      'scene_id' => 'sc-2',
      'location_id' => 'room-2',
      'affiliations' => [['institution_id' => 'inst-2', 'standing' => 'member']],
    ]];
    $second['objects']['actors']['relationships'] = [];
    $second['objects']['institutions'] = [
      ['institution_id' => 'inst-2', 'domain' => 'state', 'name' => 'Other', 'leader_actor_id' => 'actor-2', 'seat_id' => 'room-2'],
    ];
    $second['objects']['rooms']['generation_specs'] = [[
      'room_id' => 'room-2',
      'dungeon_id' => 'dist-2',
      'chapter_id' => 'ch-2',
      'scene_id' => 'sc-2',
    ]];
    $second['objects']['dungeons']['generation_specs'] = [[
      'dungeon_id' => 'dist-2',
      'chapter_id' => 'ch-2',
      'entrance_room' => 'room-2',
    ]];
    $database = $this->draftDatabase(['draft-1' => $first, 'draft-2' => $second]);
    $service = $this->buildDraftService($database);

    $graphs = $service->dependencyGraphsForSubject('actor', 'actor-1');
    $this->assertSame(['draft-1'], array_column($graphs, 'draft_id'));
    $this->assertSame([], $service->dependencyGraphsForSubject('room', 'actor-1'));
    $this->assertSame(['draft-2'], array_column($service->dependencyGraphsForSubject('district', 'dist-2'), 'draft_id'));
  }

  public function testServiceDraftScopeExcludesOtherStorylines(): void {
    $first = $this->draft();
    $second = $this->draft(['storyline_id' => 'story-2']);
    $second['process_flow']['scenes'][0]['character_ids'] = ['actor-1'];
    $database = $this->draftDatabase(['draft-1' => $first, 'draft-2' => $second]);
    $service = $this->buildDraftService($database);

    $all = array_column($service->dependencyGraphsForSubject('actor', 'actor-1'), 'draft_id');
    sort($all);
    $this->assertSame(['draft-1', 'draft-2'], $all);
    $this->assertSame(['draft-2'], array_column($service->dependencyGraphsForSubject('actor', 'actor-1', 'draft-2'), 'draft_id'));
  }

  public function testServiceMatchesFindingsThatTargetSubject(): void {
    $draft = $this->draft();
    $draft['objects']['actors']['generation_specs'][0]['affiliations'][] = ['institution_id' => 'inst-missing', 'standing' => 'member'];
    $database = $this->draftDatabase(['draft-1' => $draft]);
    $service = $this->buildDraftService($database);
    // inst-missing is not a node, but the dangling finding names it as target.
    $graphs = $service->dependencyGraphsForSubject('institution', 'inst-missing');
    $this->assertCount(1, $graphs);
    $this->assertSame('draft-1', $graphs[0]['draft_id']);
  }

  public function testServiceRejectsInvalidSubject(): void {
    $service = $this->buildDraftService($this->draftDatabase([]));
    foreach ([['scene', 'sc-1'], ['actor', ''], ['actor', '   '], ['room', '']] as [$kind, $id]) {
      try {
        $service->dependencyGraphsForSubject($kind, $id);
        $this->fail('Expected invalid dependency graph subject to throw.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('dependency_graph_subject_invalid:' . $kind . ':' . $id, $exception->getMessage());
      }
    }
  }

}
