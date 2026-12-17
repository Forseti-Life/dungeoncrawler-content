<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;

/**
 * Covers deterministic objective type classification and evaluation.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class ObjectiveTypeServiceTest extends UnitTestCase {

  /**
   * A captured registry remains isolated and rejects content changes.
   */
  public function testCapturedObjectiveRegistryIsIsolatedAndRejectsTampering(): void {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => TRUE]);
    $service = new class(ObjectiveTypeTestFactory::catalog()) extends ObjectiveTypeService {

      /**
       * Simulates the registry changing after capture.
       */
      public function replaceRegistry(array $registry): void {
        $this->objectiveTypeRegistry = $registry;
      }

    };
    $pin = $service->describeStorylineObjectiveTypeSource($validation);
    $captured = $service->withStorylineObjectiveTypeSource($pin, $validation);
    $original = $captured->getObjectiveTypeDefinition('collect');
    $this->assertNotSame([], $original);
    $service->replaceRegistry(['objective_options' => []]);
    $this->assertSame([], $service->getObjectiveTypeDefinition('collect'));
    $this->assertSame($original, $captured->getObjectiveTypeDefinition('collect'));
    $pin['snapshot']['registry']['objective_options'][0]['type'] = 'changed';
    $this->expectExceptionMessage('storyline_objective_type_source_integrity_invalid');
    $service->withStorylineObjectiveTypeSource($pin, $validation);
  }

  /**
   * Invalid objective registries cannot be captured.
   */
  public function testCapturedObjectiveRegistryRejectsInvalidContent(): void {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => FALSE]);
    $this->expectExceptionMessage('storyline_objective_type_source_invalid');
    ObjectiveTypeTestFactory::service()->describeStorylineObjectiveTypeSource($validation);
  }

  /**
   * Verifies the service derives stable objective types from objective payloads.
   */
  public function testDetermineObjectiveTypeFallsBackDeterministically(): void {
    $service = ObjectiveTypeTestFactory::service();

    $options = $service->getObjectiveTypeOptions();
    $this->assertCount(7, $options);
    $this->assertContains('collect', array_column($options, 'type'));
    $this->assertContains('composite', array_column($options, 'type'));

    $this->assertSame('collect', $service->determineObjectiveType([
      'objective_id' => 'collect-relic',
      'item' => 'Ancient Relic',
      'target_count' => 1,
    ]));
    $this->assertSame('explore', $service->determineObjectiveType([
      'objective_id' => 'reach-vault',
      'location' => 'Vault Entrance',
    ]));
    $this->assertSame('escort', $service->determineObjectiveType([
      'objective_id' => 'escort-scholar',
      'destination' => 'Safehouse',
    ]));
    $this->assertSame('composite', $service->determineObjectiveType([
      'objective_id' => 'investigate-library',
      'children' => [['objective_id' => 'child']],
    ]));
  }

  /**
   * Verifies completion refresh uses child-objective completion deterministically.
   */
  public function testRefreshCompletionUsesNormalizedCriteria(): void {
    $service = ObjectiveTypeTestFactory::service();
    $objective = [
      'objective_id' => 'investigate-library',
      'description' => 'Investigate the library.',
      'children' => [
        [
          'objective_id' => 'question-warden',
          'type' => 'investigate',
          'current' => 1,
          'target_count' => 1,
          'completed' => FALSE,
        ],
        [
          'objective_id' => 'report-back',
          'type' => 'interact',
          'completed' => TRUE,
        ],
      ],
    ];

    $this->assertTrue($service->refreshCompletion($objective));
    $this->assertSame('all_children', $objective['completion_criteria']['kind']);
    $this->assertTrue($objective['children'][0]['completed']);
    $this->assertTrue($objective['completed']);
  }

  /**
   * Verifies placeholder handoff locations are rejected by objective validation.
   */
  public function testValidateObjectiveDefinitionRejectsPlaceholderNextStoryLocation(): void {
    $service = ObjectiveTypeTestFactory::service();

    $errors = $service->validateObjectiveDefinition([
      'objective_id' => 'follow-best-lead',
      'type' => 'explore',
      'description' => 'Follow the strongest tavern lead.',
      'location' => 'next_story_location',
      'completion_criteria' => [
        'kind' => 'flag',
        'metric' => 'discovered',
        'required_value' => TRUE,
        'description' => 'Discover the required location.',
      ],
    ]);

    $this->assertNotSame([], $errors);
    $this->assertStringContainsString('next_story_location', implode('; ', $errors));
  }

  /**
   * Unknown captured completion kinds fail loudly instead of being replaced.
   */
  public function testUnknownCompletionKindFailsLoudly(): void {
    $service = ObjectiveTypeTestFactory::service();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('objective_completion_kind_unknown:mystery');
    $service->normalizeCompletionCriteria(
      ['kind' => 'mystery'],
      ['objective_id' => 'bad-kind', 'type' => 'collect'],
    );
  }

  /**
   * Composite is an authorable row type with children in the catalog.
   */
  public function testCompositeIsAuthorableAndDeclaresNestedChildren(): void {
    $service = ObjectiveTypeTestFactory::service();
    $this->assertSame(
      ['collect', 'kill', 'investigate', 'interact', 'explore', 'escort', 'composite'],
      $service->getAuthoringObjectiveTypeSlugs(),
    );
    $this->assertTrue($service->isAuthoringObjectiveType('composite'));
    $this->assertContains('composite', $service->getSupportsChildrenTypes());
    $this->assertContains('escort', $service->getSupportsChildrenTypes());
    $this->assertNotContains('collect', $service->getSupportsChildrenTypes());
    $this->assertNotContains('composite', $service->getPlayerInteractionTypes());
  }

  /**
   * Composite objectives require all_children completion and at least one child.
   */
  public function testCompositeObjectiveValidationRequiresChildrenAndAllChildrenKind(): void {
    $service = ObjectiveTypeTestFactory::service();
    $this->assertSame([], $service->validateObjectiveDefinition($this->compositeObjective('search-wreck', [$this->collectObjective('collect-rock')])));
    $this->assertStringContainsString(
      'composite objective requires at least one child objective',
      implode('; ', $service->validateObjectiveDefinition($this->compositeObjective('search-wreck', []))),
    );
    $this->assertStringContainsString(
      'composite objective completion_criteria.kind must be all_children',
      implode('; ', $service->validateObjectiveDefinition($this->compositeObjective('search-wreck', [$this->collectObjective('collect-rock')], 'count'))),
    );
  }

  /**
   * Nested child errors are reported at their inline path.
   */
  public function testCompositeChildValidationReportsInlinePath(): void {
    $service = ObjectiveTypeTestFactory::service();
    $invalid = $this->collectObjective('collect-rock');
    unset($invalid['completion_criteria']);
    $errors = implode('; ', $service->validateObjectiveDefinition($this->compositeObjective('search-wreck', [$invalid])));
    $this->assertStringContainsString('objective.children[0]: missing required field completion_criteria', $errors);

    $errors = implode('; ', $service->validateObjectiveDefinition($this->compositeObjective('search-wreck', ['not-an-object'])));
    $this->assertStringContainsString('objective.children[0]: child objective must be an object', $errors);
  }

  /**
   * Duplicate child IDs and ancestor cycles are rejected inside inline children.
   */
  public function testCompositeObjectiveValidationRejectsDuplicateAndCyclicChildIds(): void {
    $service = ObjectiveTypeTestFactory::service();
    $duplicate = $this->compositeObjective('search-wreck', [$this->collectObjective('child-one'), $this->collectObjective('child-one')]);
    $this->assertStringContainsString(
      'objective.children[1]: duplicate child objective_id child-one',
      implode('; ', $service->validateObjectiveDefinition($duplicate)),
    );

    $cycle = $this->compositeObjective('child-one', [$this->collectObjective('collect-rock')]);
    $cycle['children'][] = $cycle;
    $this->assertStringContainsString(
      'cyclic child ownership for objective child-one',
      implode('; ', $service->validateObjectiveDefinition($cycle)),
    );
  }

  /**
   * Only composite and escort accept inline children.
   */
  public function testNonChildObjectiveTypeRejectsInlineChildren(): void {
    $service = ObjectiveTypeTestFactory::service();
    $collect = $this->collectObjective('collect-rock');
    $collect['children'] = [$this->collectObjective('collect-nested')];
    $this->assertStringContainsString(
      'objective type collect does not support children',
      implode('; ', $service->validateObjectiveDefinition($collect)),
    );

    $escort = [
      'objective_id' => 'escort-guide',
      'type' => 'escort',
      'description' => 'Escort the guide.',
      'destination' => 'safehouse',
      'completion_criteria' => ['kind' => 'flag', 'metric' => 'arrived', 'required_value' => TRUE],
      'children' => [$this->collectObjective('collect-supplies')],
    ];
    $this->assertSame([], $service->validateObjectiveDefinition($escort));
  }

  /**
   * Child IDs share one ownership namespace across phases and sibling parents.
   */
  public function testObjectivePhasesRejectDuplicateChildIdsAcrossPhases(): void {
    $service = ObjectiveTypeTestFactory::service();
    $phases = [
      ['phase' => 1, 'objectives' => [$this->compositeObjective('phase-one-parent', [$this->collectObjective('shared-child')])]],
      ['phase' => 2, 'objectives' => [$this->compositeObjective('phase-two-parent', [$this->collectObjective('shared-child')])]],
    ];
    $errors = $service->validateObjectivePhases($phases);
    $this->assertStringContainsString('duplicate child objective_id shared-child', implode('; ', $errors));
  }

  private function collectObjective(string $id): array {
    return [
      'objective_id' => $id,
      'type' => 'collect',
      'description' => 'Collect the ' . $id . '.',
      'item' => 'rock',
      'completion_criteria' => [
        'kind' => 'count',
        'metric' => 'current',
        'required_value' => 1,
        'target_count' => 1,
      ],
    ];
  }

  private function compositeObjective(string $id, array $children, string $kind = 'all_children'): array {
    return [
      'objective_id' => $id,
      'type' => 'composite',
      'description' => 'Complete every step of ' . $id . '.',
      'children' => $children,
      'completion_criteria' => [
        'kind' => $kind,
        'metric' => 'children_completed',
        'required_value' => TRUE,
      ],
    ];
  }

  public function testCanonicalLocationIdSatisfiesTravelObjectiveContracts(): void {
    $service = ObjectiveTypeTestFactory::service();
    foreach ([
      ['type' => 'explore', 'objective_id' => 'reach-room'],
      ['type' => 'escort', 'objective_id' => 'escort-clan'],
    ] as $objective) {
      $errors = $service->validateObjectiveDefinition($objective + [
        'description' => 'Reach the anchored room.',
        'location_id' => 'room-a',
        'completion_criteria' => ['kind' => 'flag', 'metric' => 'arrived', 'required_value' => TRUE],
      ]);
      $this->assertSame([], $errors);
    }
  }

}
