<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeEventStoreService;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeService;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeStateStoreService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group relationship_attitude
 */
class RelationshipAttitudeServiceTest extends UnitTestCase {

  public function testTemporarySpellImprovesOnlyItsDirectedEdge(): void {
    $states = $this->createMock(RelationshipAttitudeStateStoreService::class);
    $states->method('findStrongestDisposition')
      ->willReturn([
        'attitude' => 'indifferent',
        'score' => 0,
        'score_source' => 'relationship_edge_state',
        'relationship_type' => 'knows',
        'status' => 'known',
      ]);
    $effects = $this->createMock(EffectLifecycleService::class);
    $effects->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $target): array {
          if ($scope !== 'participant' || $target !== 'dog') {
            return [];
          }
          return [[
            'definition_id' => 'spell-tame-attitude',
            'value_payload' => [
              'kind' => 'relationship_attitude_override',
              'attitude_step' => 1,
              'against_entity_ref' => 'caster',
            ],
          ]];
        }
      );
    $service = new RelationshipAttitudeService(
      $this->createMock(RelationshipManagerService::class),
      $this->createMock(RelationshipAttitudeEventStoreService::class),
      $states,
      $effects
    );

    $result = $service->resolveEdgeDispositionDetails(
      'dog',
      'caster',
      7
    );

    $this->assertSame('indifferent', $result[
      'attitude_before_temporary_effect'
    ]);
    $this->assertSame('friendly', $result['attitude']);
    $this->assertSame(50, $result['score']);
    $this->assertSame(
      'temporary_relationship_effect',
      $result['score_source']
    );
  }

  public function testTemporarySpellDoesNotAffectAnotherTarget(): void {
    $states = $this->createMock(RelationshipAttitudeStateStoreService::class);
    $states->method('findStrongestDisposition')
      ->willReturn([
        'attitude' => 'indifferent',
        'score' => 0,
        'score_source' => 'relationship_edge_state',
      ]);
    $effects = $this->createMock(EffectLifecycleService::class);
    $effects->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-tame-attitude',
      'value_payload' => [
        'kind' => 'relationship_attitude_override',
        'attitude_step' => 1,
        'against_entity_ref' => 'other-caster',
      ],
    ]]);
    $service = new RelationshipAttitudeService(
      $this->createMock(RelationshipManagerService::class),
      $this->createMock(RelationshipAttitudeEventStoreService::class),
      $states,
      $effects
    );

    $result = $service->resolveEdgeDispositionDetails(
      'dog',
      'caster',
      7
    );

    $this->assertSame('indifferent', $result['attitude']);
    $this->assertArrayNotHasKey(
      'attitude_before_temporary_effect',
      $result
    );
  }

}
