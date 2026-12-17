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
