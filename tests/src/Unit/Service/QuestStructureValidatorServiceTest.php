<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\QuestDependencyProjectionService;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineDraftIdIntegrityService;
use Drupal\Tests\dungeoncrawler_content\Support\MultiSetCanonicalCatalog;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Covers the structured draft validator used by build and publish flows.
 *
 * @group dungeoncrawler_content
 * @group quest_subsystem
 */
class QuestStructureValidatorServiceTest extends UnitTestCase {

  private function validator(
    ?CanonicalCatalogService $catalog = NULL,
    ?ObjectiveTypeService $objectiveTypes = NULL,
    ?CanonicalDefinitionService $definitions = NULL,
    ?StorylineDraftIdIntegrityService $idIntegrity = NULL,
    ?QuestDependencyProjectionService $dependencies = NULL,
  ): QuestStructureValidatorService {
    return new QuestStructureValidatorService($catalog, $objectiveTypes, $definitions, $idIntegrity, $dependencies);
  }

  private function seedCatalog(): MultiSetCanonicalCatalog {
    $objective = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/objective_types.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $reserved = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/reserved_ids.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    return new MultiSetCanonicalCatalog([
      CanonicalCatalogService::SET_OBJECTIVE_TYPES => [
        'entries' => $objective['entries'],
        'set_version' => '2.4.0',
        'schema_version' => (string) ($objective['schema_version'] ?? '1.0.0'),
        'label' => (string) ($objective['label'] ?? 'Objective types'),
        'source_hash' => str_repeat('a', 64),
      ],
      CanonicalCatalogService::SET_RESERVED_IDS => [
        'entries' => $reserved['entries'],
        'set_version' => '3.1.0',
        'schema_version' => (string) ($reserved['schema_version'] ?? '1.0.0'),
        'label' => (string) ($reserved['label'] ?? 'Reserved ids'),
        'source_hash' => str_repeat('b', 64),
      ],
    ]);
  }

  private function rocksDraft(): array {
    return json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
  }

  private function basePayload(): array {
    return [
      'schema_version' => 'storyline-authoring-draft-v1',
      'storyline_id' => 'test-storyline',
      'title' => 'Test Storyline',
      'metadata' => ['tombstones' => []],
      'objects' => [
        'items' => [
          'generation_specs' => [
            ['item_id' => 'item-rock', 'quantity' => 10],
          ],
        ],
      ],
      'process_flow' => [
        'chapters' => [
          ['chapter_id' => 'chapter-one', 'title' => 'Chapter One', 'order' => 1],
        ],
        'journal_entries' => [
          [
            'scene_id' => 'scene-one',
            'chapter_id' => 'chapter-one',
            'order' => 1,
            'title' => 'Scene One',
            'summary' => 'Opening scene.',
            'trigger' => ['type' => 'storyline_entry'],
          ],
        ],
        'tasks' => [
          [
            'task_id' => 'task-rock',
            'chapter_id' => 'chapter-one',
            'scene_id' => 'scene-one',
            'status' => 'available',
            'goal_text' => 'Collect all 7 rocks.',
            'approaches' => [
              [
                'approach_id' => 'approach-search',
                'label' => 'Search',
                'visibility' => 'known',
                'outcome_label' => 'Found them.',
                'objective_ids' => ['objective-rock'],
              ],
            ],
            'quest_metadata' => [
              'quest_type' => 'module_story',
              'level_min' => 1,
              'level_max' => 5,
              'estimated_duration_minutes' => 15,
              'tags' => ['rocks'],
              'rewards' => ['xp' => 10, 'gold' => 5],
              'story_impact' => ['world_state_changes' => []],
              'prerequisites' => ['level_min' => 1, 'level_max' => 5],
              'gm_notes' => '',
            ],
          ],
        ],
        'objectives' => [
          [
            'objective_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'type' => 'collect',
            'description' => 'Collect the rocks.',
            'item' => 'item-rock',
            'required' => 7,
          ],
        ],
        'branch_choices' => [],
        'conflicts' => [],
      ],
    ];
  }

  private function baseDraft(array $overrides = []): array {
    $payload = $this->basePayload();
    return array_replace_recursive(['payload' => $payload, 'revision' => 3], $overrides);
  }

  private function codes(array $result, string $severity = 'error'): array {
    $codes = [];
    foreach ($result['findings'] as $finding) {
      if (($finding['severity'] ?? '') === $severity) {
        $codes[] = $finding['code'];
      }
    }
    return array_values(array_unique($codes));
  }

  private function findFinding(array $result, string $code, ?string $path = NULL): ?array {
    foreach ($result['findings'] as $finding) {
      if (($finding['code'] ?? '') === $code && ($path === NULL || ($finding['path'] ?? '') === $path)) {
        return $finding;
      }
    }
    return NULL;
  }

  public function testResultShapeAndProfilePassthrough(): void {
    $result = $this->validator()->validateDraft($this->baseDraft(), 'custom-profile');
    foreach ([
      'profile',
      'valid',
      'errors',
      'warnings',
      'findings',
      'error_count',
      'warning_count',
      'bindings',
      'playable_tasks',
      'task_playability',
      'completeness_percent',
    ] as $key) {
      $this->assertArrayHasKey($key, $result);
    }
    $this->assertSame('custom-profile', $result['profile']);
    $this->assertTrue($result['valid']);
    $this->assertSame(0, $result['error_count']);
    $this->assertSame(0, $result['warning_count']);
    $this->assertSame([], $result['errors']);
    $this->assertSame([], $result['warnings']);
    $this->assertSame(['task-rock'], $result['playable_tasks']);
    $this->assertTrue($result['task_playability']['task-rock']['playable']);
    $this->assertSame(100, $result['task_playability']['task-rock']['completion_percent']);
    $this->assertSame(100, $result['completeness_percent']);
  }

  public function testRocksFixtureIsValidAndPlayableWithoutDependencies(): void {
    $result = $this->validator()->validateDraft($this->rocksDraft());
    $this->assertFalse($result['valid'], 'Rocks fixture must now block when quest metadata defaults are implicit.');
    $this->assertSame(1, $result['error_count']);
    $this->assertContains('quest_metadata_default_used', $this->codes($result, 'error'));
    $this->assertContains('objective_item_quantity_unspecified', $this->codes($result, 'warning'));
    $metadata = $this->findFinding($result, 'quest_metadata_default_used', 'process_flow.tasks.quest_metadata');
    $this->assertNotNull($metadata);
    $this->assertSame(
      "Task 'available' needs quest metadata. Set a quest type, level range, duration, and rewards/prerequisites/story impact where applicable; use a storyline quest_defaults block or task.quest_metadata.",
      $metadata['message'],
    );
    $quantity = $this->findFinding(
      $result,
      'objective_item_quantity_unspecified',
      'process_flow.objective_completion_criteria[0].item',
    );
    $this->assertNotNull($quantity);
    $this->assertStringContainsString('has no declared supply quantity.', $quantity['message']);
    $this->assertSame(['available'], $result['playable_tasks']);
    $this->assertTrue($result['task_playability']['available']['playable']);
    $this->assertSame(100, $result['task_playability']['available']['completion_percent']);
    $this->assertSame(100, $result['completeness_percent']);
  }

  public function testCollectSeriesObjectiveDetectsMissingNumberedObjectives(): void {
    $draft = $this->baseDraft();
    $draft['payload']['objects']['items']['generation_specs'] = [
      ['item_id' => 'rock', 'quantity' => 7],
      ['item_id' => 'rock-1', 'quantity' => 1],
      ['item_id' => 'rock-2', 'quantity' => 1],
      ['item_id' => 'rock-3', 'quantity' => 1],
      ['item_id' => 'rock-4', 'quantity' => 1],
      ['item_id' => 'rock-5', 'quantity' => 1],
    ];
    $draft['payload']['process_flow']['tasks'] = [
      [
        'task_id' => 'task-all',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'status' => 'available',
        'goal_text' => 'Pick up all seven rocks.',
        'quest_metadata' => [
          'quest_type' => 'module_story',
          'level_min' => 1,
          'level_max' => 5,
          'estimated_duration_minutes' => 15,
          'rewards' => ['xp' => 10],
          'story_impact' => ['world_state_changes' => []],
          'prerequisites' => ['level_min' => 1, 'level_max' => 5],
        ],
      ],
    ];
    for ($i = 1; $i <= 5; $i++) {
      $draft['payload']['process_flow']['tasks'][] = [
        'task_id' => "task-rock-$i",
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
        'status' => 'available',
        'goal_text' => "Pick up rock $i.",
        'quest_metadata' => [
          'quest_type' => 'module_story',
          'level_min' => 1,
          'level_max' => 5,
          'estimated_duration_minutes' => 15,
          'rewards' => ['xp' => 1],
          'story_impact' => ['world_state_changes' => []],
          'prerequisites' => ['level_min' => 1, 'level_max' => 5],
        ],
      ];
    }
    $draft['payload']['process_flow']['objectives'] = [[
      'objective_id' => 'objective-all-rocks',
      'task_id' => 'task-all',
      'type' => 'collect',
      'description' => 'Pick up all seven rocks.',
      'item' => 'rock',
    ]];
    for ($i = 1; $i <= 5; $i++) {
      $draft['payload']['process_flow']['objectives'][] = [
        'objective_id' => "objective-rock-$i",
        'task_id' => "task-rock-$i",
        'type' => 'collect',
        'description' => "Pick up rock $i.",
        'item' => "rock-$i",
      ];
    }
    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    $this->assertContains('objective_collect_series_incomplete', $codes);
    $finding = $this->findFinding($result, 'objective_collect_series_incomplete');
    $this->assertNotNull($finding);
    $this->assertStringContainsString('collect 7', (string) $finding['message']);
  }

  public function testWrapperAndRawPayloadBothValidate(): void {
    $wrapper = $this->rocksDraft();
    $raw = $wrapper['payload'];
    $validator = $this->validator();
    $from_wrapper = $validator->validateDraft($wrapper);
    $from_raw = $validator->validateDraft($raw);
    $this->assertFalse($from_wrapper['valid']);
    $this->assertFalse($from_raw['valid']);
    $this->assertSame($from_wrapper['bindings']['draft_payload_hash'], $from_raw['bindings']['draft_payload_hash']);
    $this->assertSame(1, $from_wrapper['bindings']['draft_revision']);
    $this->assertSame(0, $from_raw['bindings']['draft_revision']);
  }

  public function testBindingsPinCatalogAndLinkedSources(): void {
    $catalog = $this->seedCatalog();
    $validator = $this->validator($catalog);
    $draft = $this->baseDraft();
    $draft['payload']['dependencies'] = [
      ['type' => 'quest', 'ref' => 'quest-other'],
      ['type' => 'actor', 'ref' => 'actor-one'],
    ];
    $draft['payload']['objects']['actors']['generation_specs'] = [
      ['actor_id' => 'actor-one', 'display_name' => 'One'],
    ];
    $draft['payload']['objects']['items']['generation_specs'][] = [
      'item_id' => 'item-other',
    ];

    $bindings = $validator->bindings($draft);
    $this->assertSame('2.4.0', $bindings['catalog']['objective_types']['set_version']);
    $this->assertSame(str_repeat('a', 64), $bindings['catalog']['objective_types']['source_hash']);
    $this->assertSame('3.1.0', $bindings['catalog']['reserved_ids']['set_version']);
    $this->assertSame(str_repeat('b', 64), $bindings['catalog']['reserved_ids']['source_hash']);
    $this->assertSame(3, $bindings['draft_revision']);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $bindings['draft_payload_hash']);
    $this->assertCount(2, $bindings['linked_sources']['dependencies']);
    $this->assertArrayHasKey('actor-one', $bindings['linked_sources']['actors']);
    $this->assertArrayHasKey('item-rock', $bindings['linked_sources']['items']);
    $this->assertArrayHasKey('item-other', $bindings['linked_sources']['items']);

    $this->assertSame($bindings, $validator->bindings($draft), 'Bindings must be deterministic.');
  }

  public function testBindingsOmitUnreadableCatalogSets(): void {
    $bindings = $this->validator()->bindings($this->baseDraft());
    $this->assertSame([], $bindings['catalog']);
  }

  public function testDuplicateIdentifiersReported(): void {
    $draft = $this->baseDraft();
    $task = $draft['payload']['process_flow']['tasks'][0];
    $draft['payload']['process_flow']['tasks'][] = $task;
    $objective = $draft['payload']['process_flow']['objectives'][0];
    $draft['payload']['process_flow']['objectives'][] = $objective;
    $draft['payload']['process_flow']['chapters'][] = $draft['payload']['process_flow']['chapters'][0];
    $draft['payload']['process_flow']['journal_entries'][] = $draft['payload']['process_flow']['journal_entries'][0];
    $draft['payload']['process_flow']['branch_choices'][] = [
      'decision_id' => 'decision-one',
      'choice_id' => 'choice-one',
      'trigger' => ['type' => 'player_choice'],
      'source_task_id' => 'task-rock',
    ];
    $draft['payload']['process_flow']['branch_choices'][] = [
      'decision_id' => 'decision-one',
      'choice_id' => 'choice-one',
      'trigger' => ['type' => 'player_choice'],
      'source_task_id' => 'task-rock',
    ];

    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    foreach ([
      'task_id_duplicate',
      'objective_duplicate_id',
      'chapter_duplicate_id',
      'scene_duplicate_id',
      'branch_choice_duplicate_id',
    ] as $code) {
      $this->assertContains($code, $codes);
    }
    $finding = $this->findFinding($result, 'task_id_duplicate', 'process_flow.tasks[1].task_id');
    $this->assertNotNull($finding);
    $this->assertSame("Task 'task-rock' is defined more than once.", $finding['message']);
  }

  public function testTaskIdFormatAndReservedChecks(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['task_id'] = 'Bad_Task';
    $result = $this->validator()->validateDraft($draft);
    $finding = $this->findFinding($result, 'task_id_invalid', 'process_flow.tasks[0].task_id');
    $this->assertNotNull($finding);
    $this->assertSame(
      "Task id 'Bad_Task' must be 2-96 lowercase alphanumeric characters separated by hyphens.",
      $finding['message'],
    );

    $reserved_draft = $this->baseDraft();
    $reserved_draft['payload']['process_flow']['tasks'][0]['task_id'] = 'available';
    $reserved_draft['payload']['process_flow']['objectives'][0]['task_id'] = 'available';
    $reserved_draft['payload']['process_flow']['tasks'][0]['approaches'][0]['approach_id'] = 'approach-search';
    $reserved_result = $this->validator($this->seedCatalog())->validateDraft($reserved_draft);
    $reserved = $this->findFinding($reserved_result, 'task_id_reserved', 'process_flow.tasks[0].task_id');
    $this->assertNotNull($reserved);
    $this->assertSame("Task id 'available' is a reserved identifier.", $reserved['message']);
  }

  public function testIdentifierIntegrityDelegationProducesReservedWordFinding(): void {
    $catalog = $this->seedCatalog();
    $integrity = new StorylineDraftIdIntegrityService($catalog);
    $validator = new QuestStructureValidatorService(NULL, NULL, NULL, $integrity, NULL);
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['task_id'] = 'available';
    $draft['payload']['process_flow']['objectives'][0]['task_id'] = 'available';

    $result = $validator->validateDraft($draft);
    $finding = $this->findFinding($result, 'draft_id_reserved_word');
    $this->assertNotNull($finding);
    $this->assertStringContainsString('task-available', $finding['message']);
  }

  public function testTaskGoalAndSceneChecks(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['scene_id'] = 'scene-missing';
    $draft['payload']['process_flow']['tasks'][0]['chapter_id'] = 'chapter-missing';
    unset($draft['payload']['process_flow']['tasks'][0]['goal_text']);
    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    $this->assertContains('task_scene_unknown', $codes);
    $this->assertContains('orphan_reference', $codes);
    $goal = $this->findFinding($result, 'task_goal_missing', 'process_flow.tasks[0].goal');
    $this->assertNotNull($goal);
    $this->assertSame("Task 'task-rock' is missing a goal.", $goal['message']);
  }

  public function testTaskGoalWithoutApproach(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['approaches'] = [];
    $draft['payload']['process_flow']['objectives'][0]['task_id'] = 'task-rock';
    $result = $this->validator()->validateDraft($draft);
    $finding = $this->findFinding($result, 'task_goal_without_approach', 'process_flow.tasks[0].approaches');
    $this->assertNotNull($finding);
    $this->assertSame("Task 'task-rock' has a goal but no approach to complete it.", $finding['message']);
    $this->assertSame([], $result['playable_tasks']);
  }

  public function testApproachFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['approaches'][0]['visibility'] = 'hidden';
    $draft['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'] = ['objective-other'];
    $draft['payload']['process_flow']['tasks'][0]['approaches'][0]['reveal_when'] = [
      'objective_id' => 'objective-missing',
    ];
    $draft['payload']['process_flow']['objectives'][] = [
      'objective_id' => 'objective-other',
      'task_id' => 'task-rock',
      'type' => 'collect',
      'description' => 'Collect more.',
      'item' => 'item-rock',
      'required' => 1,
    ];
    $draft['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'][] = 'objective-rock';

    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    $this->assertContains('approach_visibility_invalid', $codes);
    $this->assertContains('approach_reveal_target_unknown', $codes);

    $orphan = $this->baseDraft();
    $orphan['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'] = [];
    $orphan_result = $this->validator()->validateDraft($orphan);
    $this->assertContains('approach_without_objectives', $this->codes($orphan_result));
    $mismatch = $this->findFinding($orphan_result, 'approach_objective_task_mismatch');
    $this->assertNull($mismatch, 'Empty approach should not also report mismatch.');

    $mismatch_draft = $this->baseDraft();
    $mismatch_draft['payload']['process_flow']['objectives'][0]['task_id'] = 'task-other';
    $mismatch_draft['payload']['process_flow']['tasks'][] = [
      'task_id' => 'task-other',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-one',
      'status' => 'available',
      'goal_text' => 'Other task.',
      'approaches' => [[
        'approach_id' => 'approach-other',
        'label' => 'Other',
        'visibility' => 'known',
        'outcome_label' => 'Done.',
        'objective_ids' => [],
      ]],
    ];
    $mismatch_result = $this->validator()->validateDraft($mismatch_draft);
    $this->assertContains('approach_objective_task_mismatch', $this->codes($mismatch_result));
    $this->assertContains('objective_orphan_task', $this->codes($mismatch_result));
  }

  public function testObjectiveContractAndSpecFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['objectives'][0]['type'] = 'banana';
    $result = $this->validator()->validateDraft($draft);
    $type = $this->findFinding($result, 'objective_type_invalid', 'process_flow.objectives[0].type');
    $this->assertNotNull($type);
    $this->assertSame("Objective 'objective-rock' has invalid type 'banana'.", $type['message']);

    $missing = $this->baseDraft();
    unset($missing['payload']['process_flow']['objectives'][0]['description']);
    $missing_result = $this->validator()->validateDraft($missing);
    $field = $this->findFinding($missing_result, 'objective_contract_missing_field', 'process_flow.objectives[0].description');
    $this->assertNotNull($field);
    $this->assertSame("Objective 'objective-rock' is missing required field 'description'.", $field['message']);

    $count = $this->baseDraft();
    $count['payload']['process_flow']['objectives'][0]['required'] = 0;
    $count_result = $this->validator()->validateDraft($count);
    $count_finding = $this->findFinding($count_result, 'objective_count_invalid', 'process_flow.objectives[0].required');
    $this->assertNotNull($count_finding);
    $this->assertSame("Objective 'objective-rock' requires a positive integer count.", $count_finding['message']);

    $spec = $this->baseDraft();
    $spec['payload']['process_flow']['objectives'][0]['item'] = 'item-missing';
    $spec_result = $this->validator()->validateDraft($spec);
    $spec_finding = $this->findFinding($spec_result, 'objective_item_spec_missing', 'process_flow.objectives[0].item');
    $this->assertNotNull($spec_finding);
    $this->assertSame("Objective 'objective-rock' requires an item specification for 'item-missing'.", $spec_finding['message']);
    $this->assertSame(
      [['label' => 'Create item spec for item-missing', 'action' => 'create_item_spec', 'payload' => ['item_id' => 'item-missing']]],
      $spec_finding['actions'],
    );

    $insufficient = $this->baseDraft();
    $insufficient['payload']['objects']['items']['generation_specs'][0]['quantity'] = 2;
    $insufficient_result = $this->validator()->validateDraft($insufficient);
    $insufficient_finding = $this->findFinding($insufficient_result, 'objective_item_quantity_insufficient', 'process_flow.objectives[0].item');
    $this->assertNotNull($insufficient_finding);
    $this->assertSame("Objective 'objective-rock' requires 7 of 'item-rock' but only 2 is available.", $insufficient_finding['message']);

    $unspecified = $this->baseDraft();
    unset($unspecified['payload']['objects']['items']['generation_specs'][0]['quantity']);
    $unspecified_result = $this->validator()->validateDraft($unspecified);
    $this->assertContains('objective_item_quantity_unspecified', $this->codes($unspecified_result, 'warning'));
  }

  public function testObjectiveActorAndLocationSpecFindings(): void {
    $actor = $this->baseDraft();
    $actor['payload']['process_flow']['objectives'][0] = [
      'objective_id' => 'objective-rock',
      'task_id' => 'task-rock',
      'type' => 'kill',
      'description' => 'Defeat the goblin.',
      'target' => 'actor-missing',
      'required' => 1,
    ];
    $actor_result = $this->validator()->validateDraft($actor);
    $actor_finding = $this->findFinding($actor_result, 'objective_actor_spec_missing', 'process_flow.objectives[0].target');
    $this->assertNotNull($actor_finding);
    $this->assertSame("Objective 'objective-rock' target 'actor-missing' is not defined.", $actor_finding['message']);
    $this->assertSame('create_actor_spec', $actor_finding['actions'][0]['action']);

    $location = $this->baseDraft();
    $location['payload']['process_flow']['objectives'][0] = [
      'objective_id' => 'objective-rock',
      'task_id' => 'task-rock',
      'type' => 'explore',
      'description' => 'Explore the cave.',
      'location' => 'location-missing',
      'required' => 1,
    ];
    $location_result = $this->validator()->validateDraft($location);
    $location_finding = $this->findFinding($location_result, 'objective_location_spec_missing', 'process_flow.objectives[0].location');
    $this->assertNotNull($location_finding);
    $this->assertSame("Objective 'objective-rock' location 'location-missing' is not defined.", $location_finding['message']);
    $this->assertSame('create_location_spec', $location_finding['actions'][0]['action']);
  }

  public function testObjectiveOrphanTaskVariants(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['objectives'][0]['task_id'] = 'task-missing';
    $result = $this->validator()->validateDraft($draft);
    $unknown = $this->findFinding($result, 'objective_orphan_task', 'process_flow.objectives[0].task_id');
    $this->assertNotNull($unknown);
    $this->assertSame('Objective "Collect the rocks." is not linked to any known quest.', $unknown['message']);

    $unreferenced = $this->baseDraft();
    $unreferenced['payload']['process_flow']['objectives'][] = [
      'objective_id' => 'objective-extra',
      'task_id' => 'task-rock',
      'type' => 'collect',
      'description' => 'Extra rocks.',
      'item' => 'item-rock',
      'required' => 1,
    ];
    $unreferenced_result = $this->validator()->validateDraft($unreferenced);
    $extra = $this->findFinding($unreferenced_result, 'objective_orphan_task', 'process_flow.objectives[1].objective_id');
    $this->assertNotNull($extra);
    $this->assertSame('Objective "Extra rocks." is not referenced by any approach of quest "Collect all 7 rocks.".', $extra['message']);
  }

  public function testCompositeObjectives(): void {
    $validator = $this->validator();
    $child = [
      'objective_id' => 'objective-child',
      'type' => 'collect',
      'description' => 'Child.',
      'item' => 'item-rock',
      'required' => 1,
    ];
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'] = ['objective-composite'];
    $draft['payload']['process_flow']['objectives'] = [
      [
        'objective_id' => 'objective-composite',
        'task_id' => 'task-rock',
        'type' => 'composite',
        'description' => 'Combined.',
        'children' => [],
      ],
    ];
    $empty_result = $validator->validateDraft($draft);
    $empty = $this->findFinding($empty_result, 'composite_children_invalid', 'process_flow.objectives.objective:objective-composite.children');
    $this->assertNotNull($empty);
    $this->assertSame("Composite objective 'objective-composite' must have at least one child objective.", $empty['message']);

    $valid = $draft;
    $valid['payload']['process_flow']['objectives'][0]['children'] = [$child];
    $valid_result = $validator->validateDraft($valid);
    $this->assertTrue($valid_result['valid'], 'Inline composite children must validate.');

    $nested = $valid;
    $nested['payload']['process_flow']['objectives'][0]['children'] = [[
      'objective_id' => 'objective-nested',
      'type' => 'composite',
      'description' => 'Nested combined.',
      'children' => [$child],
    ]];
    $nested_result = $validator->validateDraft($nested);
    $this->assertTrue($nested_result['valid'], 'Nested inline composite children must validate.');

    $missing_child_target = $valid;
    $missing_child_target['payload']['process_flow']['objectives'][0]['children'][0]['item'] = 'item-missing';
    $missing_target_result = $validator->validateDraft($missing_child_target);
    $child_item = $this->findFinding($missing_target_result, 'objective_item_spec_missing', 'process_flow.objectives[0].children[0].item');
    $this->assertNotNull($child_item);
    $this->assertStringContainsString("item specification for 'item-missing'", $child_item['message']);

    $duplicate = $valid;
    $duplicate['payload']['process_flow']['objectives'][0]['children'][] = $child;
    $duplicate_result = $validator->validateDraft($duplicate);
    $duplicate_finding = $this->findFinding($duplicate_result, 'composite_children_invalid', 'process_flow.objectives.objective:objective-composite.children');
    $this->assertNotNull($duplicate_finding);
    $this->assertSame("Composite objective 'objective-composite' has duplicate child 'objective-child'.", $duplicate_finding['message']);

    $top_level_collision = $valid;
    $top_collision_child = $child;
    $top_collision_child['task_id'] = 'task-rock';
    $top_level_collision['payload']['process_flow']['objectives'][] = $top_collision_child;
    $top_level_collision['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'][] = 'objective-child';
    $collision_result = $validator->validateDraft($top_level_collision);
    $collision = $this->findFinding($collision_result, 'composite_children_invalid', 'process_flow.objectives.objective:objective-composite.children');
    $this->assertNotNull($collision);
    $this->assertSame("Composite objective 'objective-composite' references child 'objective-child', which is also a top-level objective.", $collision['message']);

    $multi_owner = $valid;
    $multi_owner['payload']['process_flow']['objectives'][] = [
      'objective_id' => 'objective-other-composite',
      'task_id' => 'task-rock',
      'type' => 'composite',
      'description' => 'Other combined.',
      'children' => [$child],
    ];
    $multi_owner['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'][] = 'objective-other-composite';
    $multi_owner_result = $validator->validateDraft($multi_owner);
    $ownership = $this->findFinding($multi_owner_result, 'composite_children_invalid', 'process_flow.objectives.objective:objective-other-composite.children');
    $this->assertNotNull($ownership);
    $this->assertSame("Composite objective 'objective-other-composite' references child 'objective-child', which is already owned by composite objective 'objective-composite'.", $ownership['message']);

    $cyclic = $valid;
    $cyclic_child = $child;
    $cyclic_child['objective_id'] = 'objective-composite';
    $cyclic['payload']['process_flow']['objectives'][0]['children'] = [$cyclic_child];
    $cyclic_result = $validator->validateDraft($cyclic);
    $cycle = $this->findFinding($cyclic_result, 'composite_children_invalid', 'process_flow.objectives.objective:objective-composite.children');
    $this->assertNotNull($cycle);
    $this->assertSame("Composite objective 'objective-composite' has a cyclic child dependency.", $cycle['message']);
  }

  public function testChapterAndSceneChecks(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['chapters'][] = [
      'chapter_id' => 'chapter-empty',
      'title' => 'Empty',
      'order' => 1,
    ];
    $draft['payload']['process_flow']['chapters'][0]['order'] = 0;
    $draft['payload']['process_flow']['journal_entries'][0]['chapter_id'] = 'chapter-missing';
    $draft['payload']['process_flow']['journal_entries'][0]['title'] = '';
    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    $this->assertContains('chapter_without_scenes', $codes);
    $this->assertContains('chapter_order_invalid', $codes);
    $this->assertContains('scene_chapter_unknown', $codes);
    $this->assertContains('scene_name_missing', $codes);
  }

  public function testSceneOrderAndReachabilityByProfile(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['journal_entries'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 1,
      'title' => 'Scene Two',
      'summary' => 'Second scene.',
      'trigger' => ['type' => 'storyline_entry'],
    ];
    $draft['payload']['process_flow']['journal_entries'][] = [
      'scene_id' => 'scene-three',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Three',
      'summary' => 'Third scene.',
      'trigger' => ['type' => 'gm_manual'],
    ];
    $draft['payload']['process_flow']['journal_entries'][] = [
      'scene_id' => 'scene-orphan',
      'chapter_id' => 'chapter-one',
      'title' => 'Orphan',
      'summary' => 'No order.',
    ];

    $editing = $this->validator()->validateDraft($draft, 'editing');
    $unreachable = $this->findFinding($editing, 'scene_unreachable', 'process_flow.journal_entries.scene:scene-orphan');
    $this->assertNotNull($unreachable);
    $this->assertSame('warning', $unreachable['severity']);
    $this->assertContains('scene_order_invalid', $this->codes($editing));

    $publish = $this->validator()->validateDraft($draft, 'publish');
    $unreachable_publish = $this->findFinding($publish, 'scene_unreachable', 'process_flow.journal_entries.scene:scene-orphan');
    $this->assertNotNull($unreachable_publish);
    $this->assertSame('error', $unreachable_publish['severity']);
  }

  public function testSceneTriggerValidation(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['journal_entries'][0]['trigger'] = ['type' => 'banana'];
    $result = $this->validator()->validateDraft($draft);
    $invalid = $this->findFinding($result, 'scene_trigger_invalid', 'process_flow.journal_entries[0].trigger.type');
    $this->assertNotNull($invalid);
    $this->assertSame("Scene 'scene-one' trigger type 'banana' is not recognized.", $invalid['message']);

    $missing_ref = $this->baseDraft();
    $missing_ref['payload']['process_flow']['journal_entries'][0]['trigger'] = ['type' => 'task_completed'];
    $missing_ref_result = $this->validator()->validateDraft($missing_ref);
    $this->assertContains('scene_trigger_invalid', $this->codes($missing_ref_result));

    $unknown_ref = $this->baseDraft();
    $unknown_ref['payload']['process_flow']['journal_entries'][0]['trigger'] = [
      'type' => 'task_completed',
      'ref_id' => 'task-missing',
    ];
    $unknown_ref_result = $this->validator()->validateDraft($unknown_ref);
    $unknown = $this->findFinding($unknown_ref_result, 'scene_trigger_ref_unknown', 'process_flow.journal_entries[0].trigger.ref_id');
    $this->assertNotNull($unknown);
    $this->assertSame("Scene 'scene-one' trigger references unknown 'task-missing'.", $unknown['message']);

    $timer = $this->baseDraft();
    $timer['payload']['process_flow']['journal_entries'][0]['trigger'] = ['type' => 'timer'];
    $timer_result = $this->validator()->validateDraft($timer);
    $condition = $this->findFinding($timer_result, 'scene_trigger_invalid', 'process_flow.journal_entries[0].trigger.condition');
    $this->assertNotNull($condition);
    $this->assertSame("Scene 'scene-one' timer trigger requires a condition.", $condition['message']);
  }

  public function testForeshadowCycleAndConflictOrphan(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['journal_entries'][0]['foreshadows_scene_id'] = 'scene-one';
    $draft['payload']['process_flow']['journal_entries'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Two',
      'summary' => 'Second.',
    ];
    $draft['payload']['process_flow']['journal_entries'][1]['foreshadows_scene_id'] = 'scene-one';
    $draft['payload']['process_flow']['conflicts'][] = [
      'conflict_id' => 'conflict-one',
      'introduced_scene_id' => 'scene-missing',
    ];
    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result, 'warning');
    $this->assertContains('scene_foreshadow_cycle', $codes);
    $orphan = $this->findFinding($result, 'orphan_reference', 'process_flow.conflicts[0].introduced_scene_id');
    $this->assertNotNull($orphan);
    $this->assertSame("Conflict 'conflict-one' references unknown scene 'scene-missing'.", $orphan['message']);
  }

  public function testTaskUnlockFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['unlocks_to'] = ['task-missing'];
    $draft['payload']['process_flow']['tasks'][0]['unlocks_after'] = ['task-missing'];
    $result = $this->validator()->validateDraft($draft);
    $unlock = $this->findFinding($result, 'task_unlock_target_unknown', 'process_flow.tasks[0].unlocks_to');
    $this->assertNotNull($unlock);
    $this->assertSame("Task 'task-rock' references unknown unlocks_to task 'task-missing'.", $unlock['message']);

    $order = $this->baseDraft();
    $order['payload']['process_flow']['journal_entries'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Two',
      'summary' => 'Second.',
    ];
    $order['payload']['process_flow']['tasks'][0]['scene_id'] = 'scene-two';
    $order['payload']['process_flow']['tasks'][] = [
      'task_id' => 'task-first',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-one',
      'status' => 'available',
      'goal_text' => 'First task.',
      'approaches' => [[
        'approach_id' => 'approach-first',
        'label' => 'First',
        'visibility' => 'known',
        'outcome_label' => 'Done.',
        'objective_ids' => ['objective-rock'],
      ]],
    ];
    $order['payload']['process_flow']['tasks'][0]['unlocks_to'] = ['task-first'];
    $order_result = $this->validator()->validateDraft($order);
    $this->assertContains('task_unlock_scene_order_conflict', $this->codes($order_result, 'warning'));
  }

  public function testBranchChoiceAndEffectFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['branch_choices'] = [[
      'decision_id' => 'decision-one',
      'choice_id' => 'choice-one',
      'trigger' => 'unparsed blob',
      'source_task_id' => 'task-rock',
      'target_task_id' => 'task-missing',
      'target_scene_id' => 'scene-missing',
      'approach_id' => 'approach-missing',
      'effects' => [
        'actors' => [['actor_id' => 'actor-missing']],
        'environment' => [['target_type' => 'room', 'target_id' => 'room-missing']],
        'storyline' => [
          ['target_type' => 'task', 'target_id' => 'task-missing'],
          ['target_type' => 'storyline', 'target_id' => 'anything'],
        ],
      ],
    ]];
    $result = $this->validator()->validateDraft($draft);
    $codes = $this->codes($result);
    foreach ([
      'choice_trigger_unparsed',
      'choice_effect_target_unknown',
      'orphan_reference',
    ] as $code) {
      $this->assertContains($code, $codes);
    }
    $this->assertNotNull($this->findFinding($result, 'choice_trigger_unparsed', 'process_flow.branch_choices[0].trigger'));
    $this->assertNotNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].target_task_id'));
    $this->assertNotNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].target_scene_id'));
    $this->assertNotNull($this->findFinding($result, 'orphan_reference', 'process_flow.branch_choices[0].approach_id'));
    $this->assertNotNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].effects.actors[0].actor_id'));
    $this->assertNotNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].effects.environment[0].target_id'));
    $this->assertNotNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].effects.storyline[0].target_id'));
    $this->assertNull($this->findFinding($result, 'choice_effect_target_unknown', 'process_flow.branch_choices[0].effects.storyline[1].target_id'));
  }

  public function testQuestMetadataValidation(): void {
    $draft = $this->baseDraft();
    $metadata = &$draft['payload']['process_flow']['tasks'][0]['quest_metadata'];
    $metadata['quest_type'] = 'side_quest';
    $metadata['level_min'] = 0;
    $metadata['level_max'] = 99;
    $metadata['estimated_duration_minutes'] = 0;
    $metadata['tags'] = 'rocks';
    $metadata['gm_notes'] = ['notes'];
    $metadata['unexpected'] = TRUE;
    $metadata['rewards'] = ['xp' => -1, 'gold' => '5'];
    $metadata['story_impact'] = ['world_state_changes' => 'not-a-list'];
    $metadata['prerequisites'] = [
      'level_min' => 0,
      'completed_quests' => 'quest-one',
      'reputation' => [['institution' => 'guild', 'minimum' => 'high']],
      'items' => [['item_id' => 'item-rock', 'quantity' => 0]],
      'unexpected' => TRUE,
    ];
    unset($metadata);

    $result = $this->validator()->validateDraft($draft);
    $paths = array_column($result['errors'], 'path');
    foreach ([
      'quest_metadata.unexpected',
      'quest_metadata.quest_type',
      'quest_metadata.level_min',
      'quest_metadata.level_max',
      'quest_metadata.estimated_duration_minutes',
      'quest_metadata.tags',
      'quest_metadata.gm_notes',
      'quest_metadata.rewards.xp',
      'quest_metadata.rewards.gold',
      'quest_metadata.story_impact.world_state_changes',
      'quest_metadata.prerequisites.unexpected',
      'quest_metadata.prerequisites.level_min',
      'quest_metadata.prerequisites.completed_quests',
      'quest_metadata.prerequisites.reputation',
      'quest_metadata.prerequisites.items',
    ] as $path) {
      $this->assertContains($path, $paths, 'Missing metadata error path ' . $path);
    }
  }

  public function testQuestMetadataLevelOrderAndRewardsFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['quest_metadata']['level_min'] = 8;
    $draft['payload']['process_flow']['tasks'][0]['quest_metadata']['level_max'] = 3;
    $draft['payload']['process_flow']['tasks'][0]['quest_metadata']['rewards'] = [
      'xp' => 5,
      'items' => [['item_id' => 'item-missing', 'quantity' => 1]],
      'reputation' => [['institution' => 'guild', 'amount' => 2]],
    ];
    $draft['payload']['process_flow']['tasks'][0]['quest_metadata']['prerequisites']['items'] = [
      ['item_id' => 'item-missing', 'quantity' => 1],
    ];
    $result = $this->validator()->validateDraft($draft);
    $level = $this->findFinding($result, 'quest_metadata_invalid', 'quest_metadata.level_min');
    $this->assertNotNull($level);
    $this->assertSame("Task 'task-rock' level_min exceeds level_max.", $level['message']);
    $reward = $this->findFinding($result, 'reward_item_spec_missing', 'quest_metadata.rewards.items');
    $this->assertNotNull($reward);
    $this->assertSame("Task 'task-rock' reward references item 'item-missing' without a generation spec.", $reward['message']);
    $this->assertSame('create_item_spec', $reward['actions'][0]['action']);
    $prereq = $this->findFinding($result, 'prerequisite_item_unknown', 'quest_metadata.prerequisites.items');
    $this->assertNotNull($prereq);
    $this->assertSame("Task 'task-rock' prerequisite references unknown item 'item-missing'.", $prereq['message']);
  }

  public function testStoryImpactTargetFindings(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][0]['quest_metadata']['story_impact'] = [
      'world_state_changes' => [
        ['target_type' => 'actor', 'target_id' => 'actor-missing'],
      ],
      'faction_standing_changes' => [
        ['faction_id' => 'faction-missing'],
      ],
      'reputation_changes' => [
        ['institution_id' => 'institution-missing'],
      ],
    ];
    $result = $this->validator()->validateDraft($draft);
    $actor = $this->findFinding($result, 'story_impact_target_unknown', 'quest_metadata.story_impact.world_state_changes.0.target_id');
    $this->assertNotNull($actor);
    $this->assertSame("Task 'task-rock' story impact references unknown actor 'actor-missing'.", $actor['message']);
    $faction = $this->findFinding($result, 'story_impact_target_unknown', 'quest_metadata.story_impact.faction_standing_changes.0.faction_id');
    $this->assertNotNull($faction);
    $this->assertSame("Task 'task-rock' story impact references unknown faction 'faction-missing'.", $faction['message']);
    $institution = $this->findFinding($result, 'story_impact_target_unknown', 'quest_metadata.story_impact.reputation_changes.0.institution_id');
    $this->assertNotNull($institution);
    $this->assertSame("Task 'task-rock' story impact references unknown institution 'institution-missing'.", $institution['message']);
  }

  public function testCompletenessWithPartialPlayableTasks(): void {
    $draft = $this->baseDraft();
    $draft['payload']['process_flow']['tasks'][] = [
      'task_id' => 'task-broken',
      'chapter_id' => 'chapter-one',
      'scene_id' => 'scene-one',
      'status' => 'available',
      'goal_text' => '',
      'approaches' => [[
        'approach_id' => 'approach-broken',
        'label' => 'Broken',
        'visibility' => 'known',
        'outcome_label' => 'Done.',
        'objective_ids' => [],
      ]],
    ];
    $result = $this->validator()->validateDraft($draft);
    $this->assertSame(['task-rock'], $result['playable_tasks']);
    $this->assertFalse($result['task_playability']['task-broken']['playable']);
    $this->assertSame(50, $result['completeness_percent']);
  }

  public function testPlayableTasksHelperMatchesValidation(): void {
    $validator = $this->validator();
    $draft = $this->baseDraft();
    $this->assertSame(['task-rock'], $validator->playableTasks($draft));
    $playability = $validator->taskPlayability($draft);
    $this->assertTrue($playability['task-rock']['playable']);
    $this->assertSame(100, $playability['task-rock']['completion_percent']);
    $this->assertSame([], $playability['task-rock']['missing']);
  }

}
