<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\Tests\dungeoncrawler_content\Support\MultiSetCanonicalCatalog;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Locks the composite objective contract across catalog, schema, builder,
 * draft validation, and published source pin replay.
 *
 * @group dungeoncrawler_content
 * @group quest_subsystem
 */
class CompositeObjectiveContractTest extends UnitTestCase {

  private function objectiveSchema(): array {
    $root = json_decode(
      (string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    return [
      'type' => 'object',
      'properties' => ['objective' => ['$ref' => '#/$defs/objective']],
      'required' => ['objective'],
      '$defs' => $root['$defs'],
    ];
  }

  private function validation(): StateValidationService {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturnCallback(
      static fn (array $registry): array => ['valid' => !empty($registry['objective_options'])],
    );
    return $validation;
  }

  private function draftCatalog(): MultiSetCanonicalCatalog {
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

  private function baseDraft(): array {
    return [
      'payload' => [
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
                  'objective_ids' => ['objective-composite'],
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
              'objective_id' => 'objective-composite',
              'task_id' => 'task-rock',
              'type' => 'composite',
              'description' => 'Combined.',
              'children' => [
                [
                  'objective_id' => 'objective-child',
                  'type' => 'collect',
                  'description' => 'Child.',
                  'item' => 'item-rock',
                  'required' => 1,
                ],
              ],
            ],
          ],
          'branch_choices' => [],
          'conflicts' => [],
        ],
      ],
      'revision' => 3,
    ];
  }

  private function findFinding(array $result, string $code, string $path): ?array {
    foreach ($result['findings'] as $finding) {
      if (($finding['code'] ?? '') === $code && ($finding['path'] ?? '') === $path) {
        return $finding;
      }
    }
    return NULL;
  }

  public function testAuthoringOptionsMatchCompositeHandlerAndChildCapability(): void {
    $service = ObjectiveTypeTestFactory::service();
    $authoring = $service->getAuthoringObjectiveTypeSlugs();
    $handlers = $service->getObjectiveTypeHandlerMap();

    $this->assertContains('composite', $authoring);
    $this->assertTrue($service->isAuthoringObjectiveType('composite'));
    $this->assertNotContains('composite', $service->getPlayerInteractionTypes());
    $this->assertSame('all_children', $handlers['composite']);
    $this->assertSame('all_children', $service->getObjectiveTypeHandler('composite'));
    $this->assertContains('composite', $service->getSupportsChildrenTypes());
    foreach ($authoring as $slug) {
      $this->assertArrayHasKey($slug, $handlers, "Authoring option '{$slug}' must have a runtime handler.");
      $this->assertNotEmpty($handlers[$slug]);
    }

    $definition = $service->getObjectiveTypeDefinition('composite');
    $this->assertTrue($definition['supports_children']);
    $this->assertSame('all_children', $definition['status_check']['mode']);
    $this->assertContains('children', $definition['object_contract']['required_fields']);

    $contract = StorylineAuthoringDraftService::collectionAuthoringContract();
    $this->assertContains('children', $contract['/process_flow/objectives']['allowed_fields']);
  }

  public function testDraftSchemaAcceptsRecursiveCompositeChildrenAndRejectsEmpty(): void {
    $validator = new DefinitionSchemaValidator();
    $schema = $this->objectiveSchema();
    $collect = [
      'objective_id' => 'child-collect',
      'type' => 'collect',
      'item' => 'item-rock',
      'description' => 'Collect a rock.',
    ];
    $valid = ['objective' => [
      'objective_id' => 'search-wreck',
      'type' => 'composite',
      'description' => 'Search the wreck.',
      'children' => [
        $collect,
        [
          'objective_id' => 'search-cabin',
          'type' => 'composite',
          'description' => 'Search the cabin.',
          'children' => [[
            'objective_id' => 'explore-bunk',
            'type' => 'explore',
            'location' => 'cabin',
            'description' => 'Look under the bunk.',
          ]],
        ],
      ],
    ]];
    $this->assertSame([], $validator->validate($schema, $valid));

    $empty = $valid;
    $empty['objective']['children'] = [];
    $findings = $validator->validate($schema, $empty);
    $this->assertSame('min_items', $findings[0]['code'] ?? NULL);
    $this->assertSame('/objective/children', $findings[0]['pointer'] ?? NULL);

    $empty_nested = $valid;
    $empty_nested['objective']['children'][1]['children'] = [];
    $nested_findings = $validator->validate($schema, $empty_nested);
    $this->assertSame('min_items', $nested_findings[0]['code'] ?? NULL);
    $this->assertSame('/objective/children/1/children', $nested_findings[0]['pointer'] ?? NULL);
  }

  public function testCompositeChildViolationsAreRejectedByBuilderAndDraftValidator(): void {
    $service = ObjectiveTypeTestFactory::service();
    $builder = new StorylineQuestRecordBuilder($service);
    $row = [
      'objective_id' => 'search-wreck',
      'type' => 'composite',
      'description' => 'Search the wreck.',
      'children' => [[
        'objective_id' => 'collect-rock',
        'type' => 'collect',
        'item' => 'rock',
        'description' => 'Collect a rock.',
        'required' => 1,
      ]],
    ];
    $phases = $builder->objectivePhases([$row]);
    $this->assertSame('all_children', $phases[0]['objectives'][0]['completion_criteria']['kind']);
    $this->assertSame('collect', $phases[0]['objectives'][0]['children'][0]['type']);
    $this->assertSame([], $service->validateObjectivePhases($phases));
    $this->assertSame([], $builder->taskRowErrors([$row]));

    $validator = new QuestStructureValidatorService($this->draftCatalog());
    $draft = $this->baseDraft();
    $valid = $validator->validateDraft($draft);
    $this->assertTrue($valid['valid'], json_encode($valid['findings'] ?? []));

    $duplicate = $draft;
    $duplicate['payload']['process_flow']['objectives'][0]['children'][] = $duplicate['payload']['process_flow']['objectives'][0]['children'][0];
    $duplicate_result = $validator->validateDraft($duplicate);
    $duplicate_finding = $this->findFinding(
      $duplicate_result,
      'composite_children_invalid',
      'process_flow.objectives.objective:objective-composite.children',
    );
    $this->assertNotNull($duplicate_finding);
    $this->assertSame("Composite objective 'objective-composite' has duplicate child 'objective-child'.", $duplicate_finding['message']);

    $collision = $draft;
    $collision['payload']['process_flow']['objectives'][] = [
      'task_id' => 'task-rock',
    ] + $collision['payload']['process_flow']['objectives'][0]['children'][0];
    $collision['payload']['process_flow']['tasks'][0]['approaches'][0]['objective_ids'][] = 'objective-child';
    $collision_result = $validator->validateDraft($collision);
    $collision_finding = $this->findFinding(
      $collision_result,
      'composite_children_invalid',
      'process_flow.objectives.objective:objective-composite.children',
    );
    $this->assertNotNull($collision_finding);
    $this->assertSame(
      "Composite objective 'objective-composite' references child 'objective-child', which is also a top-level objective.",
      $collision_finding['message'],
    );

    $cyclic = $draft;
    $cyclic['payload']['process_flow']['objectives'][0]['children'][0]['objective_id'] = 'objective-composite';
    $cyclic_result = $validator->validateDraft($cyclic);
    $cyclic_finding = $this->findFinding(
      $cyclic_result,
      'composite_children_invalid',
      'process_flow.objectives.objective:objective-composite.children',
    );
    $this->assertNotNull($cyclic_finding);
    $this->assertSame("Composite objective 'objective-composite' has a cyclic child dependency.", $cyclic_finding['message']);
  }

  public function testPublishedCompositeSourcePinCapturesAndReplaysCompositeHandler(): void {
    $validation = $this->validation();
    $pin = (new ObjectiveTypeService(ObjectiveTypeTestFactory::catalog()))
      ->describeStorylineObjectiveTypeSource($validation);
    $this->assertSame('storyline-objective-type-source-v1', $pin['snapshot']['schema_version']);
    $options = array_column($pin['snapshot']['registry']['objective_options'], 'type');
    $this->assertContains('composite', $options);

    $replay = (new ObjectiveTypeService())->withStorylineObjectiveTypeSource($pin, $validation);
    $this->assertSame('all_children', $replay->getObjectiveTypeHandler('composite'));
    $this->assertContains('composite', $replay->getSupportsChildrenTypes());
    $this->assertContains('composite', $replay->getAuthoringObjectiveTypeSlugs());
    $this->assertSame(
      array_column(ObjectiveTypeTestFactory::service()->getObjectiveTypeOptionsWithMetadata(), 'type'),
      array_column($replay->getObjectiveTypeOptionsWithMetadata(), 'type'),
    );
    $replay_composite = array_values(array_filter(
      $replay->getObjectiveTypeOptionsWithMetadata(),
      static fn (array $option): bool => $option['type'] === 'composite',
    ))[0];
    $this->assertSame('all_children', $replay_composite['handler']);
    $this->assertSame('pinned', $replay_composite['status']);

    $tampered = $pin;
    $tampered['snapshot']['registry']['objective_options'][6]['handler'] = 'flag';
    try {
      (new ObjectiveTypeService())->withStorylineObjectiveTypeSource($tampered, $validation);
      $this->fail('A tampered composite source pin must not replay.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_objective_type_source_integrity_invalid', $exception->getMessage());
    }
  }

}
