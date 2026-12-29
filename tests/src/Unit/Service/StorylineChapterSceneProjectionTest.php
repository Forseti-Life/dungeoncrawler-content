<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies publication projection of explicit chapters/scenes.
 *
 * @group dungeoncrawler_content
 */
class StorylineChapterSceneProjectionTest extends UnitTestCase {

  private function service(): StorylineAuthoringDraftService {
    return (new \ReflectionClass(StorylineAuthoringDraftService::class))
      ->newInstanceWithoutConstructor();
  }

  private function chapters(StorylineAuthoringDraftService $service, array $payload, array $map = []): array {
    if ($map === []) {
      $map = [
        'task-a' => 'story-quest-task-a',
        'task-b' => 'story-quest-task-b',
      ];
    }
    return (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildChaptersFromDraft'))
      ->invoke($service, $payload, $map);
  }

  private function explicitPayload(array $flow, array $chapters): array {
    return [
      'storyline_id' => 'story-1',
      'title' => 'Story One',
      'description' => 'A description.',
      'process_flow' => $flow,
      'objects' => ['items' => ['generation_specs' => []]],
      'chapters' => $chapters,
    ];
  }

  private function questline(StorylineAuthoringDraftService $service, array $tasks, array $choices = [], array $objectives = []): array {
    return (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildQuestlineFromTaskRows'))
      ->invoke($service, 'story-1', $tasks, $choices, $objectives);
  }

  public function testExplicitChaptersProjectSceneOwnershipAndDerivedQuestIds(): void {
    $service = $this->service();
    $payload = $this->explicitPayload([
      'tasks' => [
        ['task_id' => 'task-a', 'scene_id' => 'scene-a', 'goal' => ['goal_id' => 'g-a', 'text' => 'A', 'completion' => 'any_approach'], 'approaches' => []],
        ['task_id' => 'task-b', 'scene_id' => 'scene-a', 'goal' => ['goal_id' => 'g-b', 'text' => 'B', 'completion' => 'any_approach'], 'approaches' => []],
      ],
      'chapters' => [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One', 'summary' => 'First chapter.'],
        ['chapter_id' => 'chapter-two', 'order' => 2, 'title' => 'Two'],
      ],
      'scenes' => [
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-a', 'order' => 2, 'title' => 'A', 'summary' => 'A scene.'],
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-b', 'order' => 1, 'title' => 'B', 'summary' => 'B scene.'],
        ['chapter_id' => 'chapter-two', 'scene_id' => 'scene-c', 'order' => 1, 'title' => 'C', 'summary' => 'C scene.'],
      ],
    ], []);
    $chapters = $this->chapters($service, $payload);
    $this->assertSame(['chapter-one', 'chapter-two'], array_column($chapters, 'chapter_id'));
    $this->assertSame(['scene-b', 'scene-a'], array_column($chapters[0]['scenes'], 'scene_id'));
    $this->assertSame([], $chapters[0]['scenes'][0]['quest_ids']);
    $this->assertSame(
      ['story-quest-task-a', 'story-quest-task-b'],
      $chapters[0]['scenes'][1]['quest_ids']);
    $this->assertSame(
      ['story-quest-task-a', 'story-quest-task-b'],
      $chapters[0]['quest_ids']);
    $this->assertSame([], $chapters[1]['quest_ids']);
  }

  public function testApproachWithoutDestinationOnFinalTaskBecomesTerminalChoice(): void {
    $service = $this->service();
    $questline = $this->questline($service, [[
      'task_id' => 'task-a',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-a',
      'status' => 'available',
      'goal' => ['goal_id' => 'g-a', 'text' => 'Collect rocks', 'completion' => 'any_approach'],
      'approaches' => [[
        'approach_id' => 'approach-a',
        'label' => 'Collect rocks',
        'visibility' => 'known',
        'objective_ids' => ['objective-a'],
      ]],
    ]], [], [[
      'objective_id' => 'objective-a',
      'task_id' => 'task-a',
      'type' => 'collect',
      'item' => 'rock',
      'required' => '7',
    ]]);

    $this->assertCount(1, $questline['quest_nodes']);
    $choices = $questline['quest_nodes'][0]['choices'] ?? [];
    $this->assertCount(1, $choices);
    $this->assertTrue((bool) ($choices[0]['terminal'] ?? FALSE));
    $this->assertSame('', (string) ($choices[0]['target_quest_id'] ?? ''));
    $this->assertSame('', (string) ($choices[0]['target_scene_id'] ?? ''));
  }

  public function testLinkedBranchChoiceWithoutDestinationOnFinalTaskBecomesTerminal(): void {
    $service = $this->service();
    $questline = $this->questline($service, [[
      'task_id' => 'task-a',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-a',
      'status' => 'available',
      'goal' => ['goal_id' => 'g-a', 'text' => 'Collect rocks', 'completion' => 'any_approach'],
      'approaches' => [[
        'approach_id' => 'approach-a',
        'label' => 'Collect rocks',
        'decision_choice_id' => 'choice-rocks',
        'visibility' => 'known',
        'objective_ids' => ['objective-a'],
      ]],
    ]], [[
      'decision_id' => 'decision-rocks',
      'choice_id' => 'choice-rocks',
      'source_task_id' => 'task-a',
      'approach_id' => 'approach-a',
      'label' => 'Collect rocks',
      'trigger' => [
        'type' => 'objective_result',
        'condition' => 'completed',
        'interaction' => 'complete',
        'source_id' => 'objective-a',
      ],
      'effects' => ['summary' => 'Collect rocks'],
    ]], [[
      'objective_id' => 'objective-a',
      'task_id' => 'task-a',
      'type' => 'collect',
      'item' => 'rock',
      'required' => '7',
    ]]);

    $this->assertCount(1, $questline['quest_nodes']);
    $choices = $questline['quest_nodes'][0]['choices'] ?? [];
    $this->assertCount(1, $choices);
    $this->assertTrue((bool) ($choices[0]['terminal'] ?? FALSE));
    $this->assertSame('', (string) ($choices[0]['target_quest_id'] ?? ''));
    $this->assertSame('', (string) ($choices[0]['target_scene_id'] ?? ''));
  }

  public function testDefaultTriggersAndGateTextUseQualifiedTypes(): void {
    $service = $this->service();
    $payload = $this->explicitPayload([
      'tasks' => [],
      'chapters' => [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One'],
        ['chapter_id' => 'chapter-two', 'order' => 2, 'title' => 'Two'],
      ],
      'scenes' => [
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-a', 'order' => 1, 'title' => 'A', 'summary' => 'A.'],
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-b', 'order' => 2, 'title' => 'B', 'summary' => 'B.'],
        ['chapter_id' => 'chapter-two', 'scene_id' => 'scene-c', 'order' => 1, 'title' => 'C', 'summary' => 'C.'],
      ],
    ], []);
    $chapters = $this->chapters($service, $payload, []);
    $gates = array_map(
      static fn(array $scene): array => $scene['gates'][0],
      array_merge($chapters[0]['scenes'], $chapters[1]['scenes']));
    $this->assertSame('storyline_entry', $gates[0]['trigger_type']);
    $this->assertSame('Begin the storyline', $gates[0]['progression_gate']);
    $this->assertSame('previous_scene_complete', $gates[1]['trigger_type']);
    $this->assertSame('Complete the previous scene', $gates[1]['progression_gate']);
    $this->assertSame('previous_scene_complete', $gates[2]['trigger_type']);
    $this->assertSame('Complete the previous scene', $gates[2]['progression_gate']);
  }

  public function testAuthoredTriggerConditionAndRefAreProjectedIntoGate(): void {
    $service = $this->service();
    $payload = $this->explicitPayload([
      'tasks' => [],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-a',
        'order' => 1,
        'title' => 'A',
        'summary' => 'A.',
        'trigger' => ['type' => 'previous_scene_complete', 'ref_id' => 'scene-zero', 'condition' => 'Complete the previous scene'],
      ]],
    ], []);
    $gate = $this->chapters($service, $payload, [])[0]['scenes'][0]['gates'][0];
    $this->assertSame('previous_scene_complete', $gate['trigger_type']);
    $this->assertSame('scene-zero', $gate['trigger_ref']);
    $this->assertSame('Complete the previous scene', $gate['trigger_condition']);
  }

  public function testCatalogTriggerTypesAreRejectedForNewAuthoring(): void {
    $service = $this->service();
    foreach (['task_completed', 'room_entered', 'player_choice', 'timer', 'gm_manual'] as $type) {
      $payload = $this->explicitPayload([
        'tasks' => [],
        'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
        'scenes' => [[
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-a',
          'order' => 1,
          'title' => 'A',
          'summary' => 'A.',
          'trigger' => ['type' => $type],
        ]],
      ], []);
      try {
        $this->chapters($service, $payload, []);
        $this->fail("Trigger type {$type} should be rejected.");
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('storyline_draft_scene_trigger_invalid:' . $type, $exception->getMessage());
      }
    }
  }

  public function testMissingAndUnknownTaskSceneBindingsThrow(): void {
    $service = $this->service();
    $base = [
      'tasks' => [['task_id' => 'task-a']],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [['chapter_id' => 'chapter-one', 'scene_id' => 'scene-a', 'order' => 1, 'title' => 'A', 'summary' => 'A.']],
    ];
    try {
      $this->chapters($service, $this->explicitPayload($base, []));
      $this->fail('Expected missing scene binding.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_draft_task_scene_required', $exception->getMessage());
    }
    $base['tasks'] = [['task_id' => 'task-a', 'scene_id' => 'scene-missing']];
    try {
      $this->chapters($service, $this->explicitPayload($base, []));
      $this->fail('Expected unknown scene binding.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_draft_task_scene_unknown:scene-missing', $exception->getMessage());
    }
  }

  public function testReorderingScenesDoesNotChangeTaskSceneAssignment(): void {
    $service = $this->service();
    $flow = [
      'tasks' => [['task_id' => 'task-a', 'scene_id' => 'scene-a']],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-a', 'order' => 1, 'title' => 'A', 'summary' => 'A.'],
        ['chapter_id' => 'chapter-one', 'scene_id' => 'scene-b', 'order' => 2, 'title' => 'B', 'summary' => 'B.'],
      ],
    ];
    $before = $this->chapters($service, $this->explicitPayload($flow, []));
    $flow['scenes'][0]['order'] = 2;
    $flow['scenes'][1]['order'] = 1;
    $after = $this->chapters($service, $this->explicitPayload($flow, []));
    $this->assertSame(['scene-b', 'scene-a'], array_column($after[0]['scenes'], 'scene_id'));
    $scene_refs_before = [];
    foreach ($before[0]['scenes'] as $scene) {
      $scene_refs_before[$scene['scene_id']] = $scene['quest_ids'];
    }
    $scene_refs_after = [];
    foreach ($after[0]['scenes'] as $scene) {
      $scene_refs_after[$scene['scene_id']] = $scene['quest_ids'];
    }
    $this->assertSame(['story-quest-task-a'], $scene_refs_before['scene-a']);
    $this->assertSame([], $scene_refs_before['scene-b']);
    ksort($scene_refs_before);
    ksort($scene_refs_after);
    $this->assertSame($scene_refs_before, $scene_refs_after);
  }

  public function testAuthoredTaskIdsMustMatchDerivedOwnership(): void {
    $service = $this->service();
    $base = [
      'tasks' => [['task_id' => 'task-a', 'scene_id' => 'scene-a']],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-a',
        'order' => 1,
        'title' => 'A',
        'summary' => 'A.',
      ]],
    ];
    $base['scenes'][0]['task_ids'] = ['task-a'];
    $this->assertSame(['story-quest-task-a'], $this->chapters($service, $this->explicitPayload($base, []))[0]['scenes'][0]['quest_ids']);
    $base['scenes'][0]['task_ids'] = ['task-b'];
    try {
      $this->chapters($service, $this->explicitPayload($base, []));
      $this->fail('Expected task_ids mismatch.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_draft_scene_task_ids_mismatch:scene-a', $exception->getMessage());
    }
  }

  public function testLegacyJournalRowsStillProjectThroughSameBuilder(): void {
    $service = $this->service();
    $payload = $this->explicitPayload([
      'tasks' => [['task_id' => 'task-a', 'scene_id' => 'scene-a']],
      'journal_entries' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-a',
        'title' => 'A',
        'summary' => 'A.',
      ]],
    ], []);
    $chapters = $this->chapters($service, $payload);
    $this->assertSame('chapter-one', $chapters[0]['chapter_id']);
    $this->assertSame(['story-quest-task-a'], $chapters[0]['scenes'][0]['quest_ids']);
    $this->assertSame('storyline_entry', $chapters[0]['scenes'][0]['gates'][0]['trigger_type']);
  }

  public function testTemplateDefinitionProjectionUsesExplicitScenes(): void {
    $service = $this->service();
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $payload = $fixture['payload'];
    $payload['process_flow']['tasks'] = [[
      'task_id' => 'task-a',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-a',
      'goal' => ['goal_id' => 'goal-a', 'text' => 'A', 'completion' => 'any_approach'],
      'approaches' => [],
    ]];
    $payload['process_flow']['objectives'] = [];
    $payload['process_flow']['objective_completion_criteria'] = [];
    $payload['process_flow']['chapters'] = [[
      'chapter_id' => 'chapter-one',
      'order' => 1,
      'title' => 'One',
    ]];
    $payload['process_flow']['scenes'] = [[
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-a',
      'order' => 1,
      'title' => 'A',
      'summary' => 'A scene.',
      'central_conflict' => 'Duty',
    ]];
    $template = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildTemplateDefinitionFromDraftPayload'))
      ->invoke($service, $payload);
    $this->assertSame(['chapter-one'], array_column($template['chapters'], 'chapter_id'));
    $this->assertSame(['scene-a'], array_column($template['chapters'][0]['scenes'], 'scene_id'));
    $this->assertSameExceptionSafe($template);
  }

  private function assertSameExceptionSafe(array $template): void {
    $this->assertSame('One', $template['chapters'][0]['name']);
    $this->assertSame('A', $template['chapters'][0]['scenes'][0]['name']);
    $this->assertSame('storyline_entry', $template['chapters'][0]['scenes'][0]['gates'][0]['trigger_type']);
    $this->assertSame(['task-a'], array_keys($template['metadata']['quest_id_map']));
    $this->assertStringStartsWith('original-rocks-shaped-fixture-task-a-', (string) ($template['metadata']['quest_id_map']['task-a'] ?? ''));
    $this->assertSame('storyline-narrative-authoring-v1', $template['metadata']['storyline_analysis']['schema_version']);
    $this->assertArrayHasKey('scene-a', $template['metadata']['storyline_analysis']['scene_annotations']);
  }

  public function testSceneRoomReferencesCarryResolvedDistrictBinding(): void {
    $captured = [];
    $service = $this->serviceWithRoomResolver(
      static function (array $rooms, array $dungeons) use (&$captured): array {
        $captured['rooms'] = $rooms;
        $captured['dungeons'] = $dungeons;
        return [
          'rooms' => [['room_id' => 'hall', 'dungeon_id' => 'district-b']],
          'resolved' => [['index' => 0, 'room_id' => 'hall', 'dungeon_id' => 'district-b', 'evidence' => 'unique_canonical_placement']],
          'unresolved' => [],
        ];
      }
    );
    $payload = $this->explicitPayload([
      'tasks' => [],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-a',
        'order' => 1,
        'title' => 'A',
        'summary' => 'A.',
        'room_ids' => ['district-a', 'hall', 'district-a'],
      ]],
    ], []);
    $payload['objects']['dungeons'] = [
      'generation_specs' => [
        ['dungeon_id' => 'district-a'],
        ['dungeon_id' => 'district-b'],
      ],
    ];
    $payload['objects']['rooms'] = [
      'generation_specs' => [
        ['room_id' => 'hall', 'dungeon_id' => 'district-b'],
      ],
    ];
    $chapters = $this->chapters($service, $payload, []);
    $references = $chapters[0]['scenes'][0]['asset_references'];
    $this->assertSame([
      [
        'asset_type' => 'district',
        'asset_id' => 'district-a',
        'asset_role' => 'scene-district',
        'source_scope' => 'scene',
      ],
      [
        'asset_type' => 'room',
        'asset_id' => 'hall',
        'asset_role' => 'scene-room',
        'source_scope' => 'scene',
        'link_data' => ['district_id' => 'district-b'],
      ],
    ], $references);
    $this->assertSame([['room_id' => 'hall', 'dungeon_id' => 'district-b']], $captured['rooms']);
    $this->assertSame(['district-a', 'district-b'], array_column($captured['dungeons'], 'dungeon_id'));
  }

  /**
   * @dataProvider unresolvedSceneRoomProvider
   */
  public function testUnresolvedSceneRoomDistrictFailsWithProducerContext(
    array $resolution,
    string $expected_suffix,
  ): void {
    $service = $this->serviceWithRoomResolver(
      static fn(array $rooms, array $dungeons): array => $resolution
    );
    $payload = $this->explicitPayload([
      'tasks' => [],
      'chapters' => [['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'One']],
      'scenes' => [[
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-a',
        'order' => 1,
        'title' => 'A',
        'summary' => 'A.',
        'room_ids' => ['hall'],
      ]],
    ], []);
    $payload['objects']['dungeons'] = [
      'generation_specs' => [
        ['dungeon_id' => 'district-a'],
        ['dungeon_id' => 'district-b'],
      ],
    ];
    try {
      $this->chapters($service, $payload, []);
      $this->fail('Expected unresolved scene room district failure.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_draft_scene_room_district_' . $expected_suffix, $exception->getMessage());
    }
  }

  public static function unresolvedSceneRoomProvider(): array {
    return [
      'multiple candidates' => [[
        'rooms' => [['room_id' => 'hall', 'dungeon_id' => '']],
        'resolved' => [],
        'unresolved' => [[
          'index' => 0,
          'room_id' => 'hall',
          'candidate_dungeon_ids' => ['district-a', 'district-b'],
          'reason' => 'multiple_canonical_sites',
        ]],
      ], 'unresolved:scene-a:hall:multiple_canonical_sites:district-a,district-b'],
      'no placement' => [[
        'rooms' => [['room_id' => 'hall', 'dungeon_id' => '']],
        'resolved' => [],
        'unresolved' => [[
          'index' => 0,
          'room_id' => 'hall',
          'candidate_dungeon_ids' => [],
          'reason' => 'no_canonical_placement',
        ]],
      ], 'unresolved:scene-a:hall:no_canonical_placement'],
      'undeclared owner' => [[
        'rooms' => [['room_id' => 'hall', 'dungeon_id' => 'district-z']],
        'resolved' => [],
        'unresolved' => [],
      ], 'undeclared:scene-a:hall:district-z'],
    ];
  }

  private function serviceWithRoomResolver(callable $resolver): StorylineAuthoringDraftService {
    $service = $this->service();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturnCallback($resolver);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))
      ->setValue($service, $manager);
    return $service;
  }


}
