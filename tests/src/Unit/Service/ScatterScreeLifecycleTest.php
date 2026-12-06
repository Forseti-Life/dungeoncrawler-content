<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\ActionTargetingService;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\EffectApplicationService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterInterface;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterRegistryService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\TargetEffectProjectionService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class ScatterScreeLifecycleTest extends UnitTestCase {

  public function testInteractClearsOneHexScatterScreeEffect(): void {
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(NULL);
    $hex = new class implements EffectTargetAdapterInterface {
      public array $calls = [];
      public function scope(): string {
        return 'hex';
      }
      public function capabilities(): array {
        return [
          'effect_host',
          'terrain_overlay',
          'visibility',
          'cover',
          'light',
        ];
      }
      public function applyMutation(
        array $target,
        array $mutation,
        array $context
      ): array {
        $this->calls[] = [$target, $mutation, $context];
        return [
          'kind' => 'effect_instance_remove',
          'expired' => TRUE,
        ];
      }
    };
    $application = new EffectApplicationService(
      $database,
      new EffectMutationContractService(),
      new EffectTargetAdapterRegistryService([$hex]),
      new CombatResolutionContractService()
    );
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $executor,
      'effectApplication'
    ))->setValue($executor, $application);
    (new \ReflectionProperty(
      $executor,
      'actionTargetingService'
    ))->setValue($executor, new class extends ActionTargetingService {
      public function normalizeTargetRefs(?string $target_id, array $params = []): array {
        return $target_id !== NULL ? [$target_id] : [];
      }
      public function validateTargetSelectionConstraints(array $target_refs, array $params = []): array {
        return ['valid' => TRUE];
      }
      public function resolveTargetingMode(string $action_type, array $params = []): string {
        return 'hex';
      }
      public function requiresTarget(string $action_type, string $mode): bool {
        return TRUE;
      }
    });
    $state = [];
    $dungeon = [];

    $result = $executor->processInteract(
      9,
      'caster',
      '4:2',
      [
        'interaction_type' => 'clear_spell_terrain',
        'definition_id' => 'spell-scatter-scree',
      ],
      $state,
      $dungeon,
      3
    );

    $this->assertTrue($result['interacted']);
    $this->assertCount(1, $hex->calls);
    $this->assertSame('hex', $hex->calls[0][0]['scope']);
    $this->assertSame('4:2', $hex->calls[0][0]['id']);
    $this->assertSame(
      'spell-scatter-scree',
      $hex->calls[0][1]['definition_id']
    );
  }

  public function testActiveScatterOverlayAddsDifficultTerrainMovementCost(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell-scatter-scree',
      'source_id' => 'caster',
      'value_payload' => [
        'kind' => 'terrain_overlay',
        'overlay' => 'rubble',
        'difficult_terrain' => TRUE,
      ],
    ]]);
    $movement = new MovementResolverService(
      new HexUtilityService(),
      new TargetEffectProjectionService($lifecycle)
    );

    $cost = $movement->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      [
        'hexes' => [[
          'id' => '1:0',
          'q' => 1,
          'r' => 0,
          'terrain_type' => 'natural_earth',
        ]],
      ]
    );

    $this->assertSame(10, $cost['cost']);
    $this->assertSame('rubble', $cost['terrain_type']);
  }

}
