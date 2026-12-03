<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\EffectApplicationService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterInterface;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterRegistryService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectApplicationServiceTest extends UnitTestCase {

  public function testAppliesMixedScopeBatchThroughOneRegistryAndResultContract(): void {
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(NULL);
    $actor = new class implements EffectTargetAdapterInterface {
      public array $calls = [];
      public function scope(): string {
        return 'participant';
      }
      public function capabilities(): array {
        return [
          'damageable',
          'healable',
          'conditionable',
          'effect_host',
          'movable',
          'action_holder',
        ];
      }
      public function applyMutation(
        array $target,
        array $mutation,
        array $context
      ): array {
        $this->calls[] = [$target, $mutation, $context];
        return ['applied' => TRUE, 'scope' => 'participant'];
      }
    };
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
        return ['applied' => TRUE, 'scope' => 'hex'];
      }
    };
    $registry = new EffectTargetAdapterRegistryService([$actor, $hex]);
    $application = new EffectApplicationService(
      $database,
      new EffectMutationContractService(),
      $registry,
      new CombatResolutionContractService()
    );
    $result = $application->apply([
      'action_id' => 'test-area-spell',
      'source' => [
        'scope' => 'participant',
        'id' => 'caster-1',
        'entity_ref' => 'caster-1',
      ],
      'targets' => [
        [
          'target' => [
            'scope' => 'participant',
            'id' => 'enemy-1',
            'entity_ref' => 'enemy-1',
          ],
          'mutations' => [[
            'kind' => 'damage',
            'delivery' => 'spell',
            'components' => [[
              'amount' => 6,
              'damage_type' => 'fire',
            ]],
          ]],
        ],
        [
          'target' => [
            'scope' => 'hex',
            'id' => '2:3',
          ],
          'mutations' => [[
            'kind' => 'terrain_overlay',
            'overlay' => 'fire',
          ]],
        ],
      ],
    ], [
      'encounter_id' => 44,
      'action_id' => 'test-area-spell',
    ]);

    $this->assertCount(1, $actor->calls);
    $this->assertCount(1, $hex->calls);
    $this->assertCount(2, $result['target_results']);
    $this->assertCount(1, $result['damage_packets']);
    $this->assertCount(1, $result['state_effect_packets']);
  }

}
