<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AfflictionManager;
use Drupal\dungeoncrawler_content\Service\Calculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\UnifiedDamageEngine;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group affliction
 */
class AfflictionManagerResolvedTest extends UnitTestCase {

  public function testResolvedFailureAppliesStageWithoutRerolling(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {combat_afflictions} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, encounter_id INTEGER, '
      . 'participant_id INTEGER, affliction_type TEXT, affliction_name TEXT, '
      . 'affliction_level INTEGER, save_type TEXT, save_dc INTEGER, '
      . 'current_stage INTEGER, max_stage INTEGER, onset TEXT, '
      . 'onset_elapsed INTEGER, max_duration INTEGER, duration_elapsed INTEGER, '
      . 'is_virulent INTEGER, consecutive_successes INTEGER, stages_json TEXT, '
      . 'status TEXT, created INTEGER, updated INTEGER)'
    );
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollNotation')
      ->willReturn(['rolls' => [2], 'subtotal' => 2, 'modifier' => 0]);
    $state = $this->createMock(UnifiedStateEffectEngine::class);
    $state->expects($this->once())
      ->method('applyConditionMutation')
      ->with(
        7,
        $this->callback(
          static fn(array $mutation): bool =>
            ($mutation['condition'] ?? '') === 'enfeebled'
            && ($mutation['value'] ?? 0) === 1
            && !empty($mutation['replace_value'])
        ),
        $this->isType('array')
      );
    $damage = $this->createMock(UnifiedDamageEngine::class);
    $damage->expects($this->once())
      ->method('applyDamageMutation')
      ->with(7, 2, 'poison', $this->isType('array'), 11);
    $manager = new AfflictionManager(
      $database,
      new Calculator($numbers),
      $this->createMock(ConditionManager::class),
      $state,
      $damage
    );

    $result = $manager->applyResolvedAffliction(
      7,
      [
        'name' => 'Spider Venom',
        'type' => 'poison',
        'level' => 1,
        'save_type' => 'Fortitude',
        'save_dc' => 17,
        'max_duration' => 4,
        'max_stage' => 2,
        'stages' => [[
          'effects' => 'enfeebled 1',
          'damage' => [['formula' => '1d4', 'type' => 'poison']],
        ], [
          'effects' => 'enfeebled 2',
          'damage' => [['formula' => '1d4', 'type' => 'poison']],
        ]],
      ],
      11,
      'failure'
    );

    $row = $manager->loadAffliction($result['affliction_id']);
    $this->assertTrue($result['applied']);
    $this->assertSame(1, $result['stage']);
    $this->assertSame('Spider Venom', $row['affliction_name']);
    $this->assertSame(17, (int) $row['save_dc']);
    $this->assertSame(1, (int) $row['current_stage']);
  }

  public function testAfflictionStageMutationReplacesConditionSeverity(): void {
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->expects($this->once())
      ->method('setConditionValueExact')
      ->with(
        7,
        'enfeebled',
        2,
        ['type' => 'affliction', 'remaining' => NULL],
        $this->isType('array'),
        11
      );
    $engine = new UnifiedStateEffectEngine(
      new CombatResolutionContractService(),
      $conditions
    );

    $engine->applyConditionMutation(
      7,
      [
        'kind' => 'condition_apply',
        'condition' => 'enfeebled',
        'value' => 2,
        'replace_value' => TRUE,
        'duration' => ['type' => 'affliction', 'remaining' => NULL],
        'source' => ['affliction' => 'Spider Venom'],
      ],
      [
        'encounter_id' => 11,
        'action_id' => 'affliction:Spider Venom',
      ]
    );
  }

  public function testGoblinPoxStageThreeCreatesConditionFloor(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {combat_afflictions} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, encounter_id INTEGER, '
      . 'participant_id INTEGER, affliction_type TEXT, affliction_name TEXT, '
      . 'affliction_level INTEGER, save_type TEXT, save_dc INTEGER, '
      . 'current_stage INTEGER, max_stage INTEGER, onset TEXT, '
      . 'onset_elapsed INTEGER, max_duration INTEGER, duration_elapsed INTEGER, '
      . 'is_virulent INTEGER, consecutive_successes INTEGER, stages_json TEXT, '
      . 'status TEXT, created INTEGER, updated INTEGER)'
    );
    $numbers = $this->createMock(NumberGenerationService::class);
    $state = $this->createMock(UnifiedStateEffectEngine::class);
    $effect_kinds = [];
    $state->expects($this->exactly(2))
      ->method('applyTargetEffectMutation')
      ->willReturnCallback(
        static function (
          array $target,
          array $mutation,
          array $context
        ) use (&$effect_kinds): array {
          $effect_kinds[] = (string) ($mutation['kind'] ?? '');
          return [
            'kind' => (string) ($mutation['kind'] ?? ''),
          ];
        }
      );
    $state->expects($this->once())
      ->method('applyConditionMutation');
    $manager = new AfflictionManager(
      $database,
      new Calculator($numbers),
      $this->createMock(ConditionManager::class),
      $state,
      $this->createMock(UnifiedDamageEngine::class)
    );

    $result = $manager->applyResolvedAffliction(
      7,
      [
        'name' => 'Goblin Pox',
        'type' => 'disease',
        'save_type' => 'Fortitude',
        'save_dc' => 17,
        'target_entity_ref' => 'target',
        'max_stage' => 3,
        'stage_by_degree' => [
          'critical_failure' => 3,
        ],
        'stages' => [
          ['effects' => 'sickened 1'],
          ['effects' => 'sickened 1, slowed 1'],
          [
            'effects' => 'sickened 1',
            'effect_mutations' => [[
              'kind' => 'effect_instance_upsert',
              'definition_id' => 'spell-goblin-pox-sickened-floor',
              'value_payload' => [
                'kind' => 'condition_floor',
                'condition' => 'sickened',
                'minimum' => 1,
              ],
            ]],
          ],
        ],
      ],
      11,
      'critical_failure'
    );

    $this->assertTrue($result['applied']);
    $this->assertSame(3, $result['stage']);
    $this->assertSame(
      ['effect_instance_remove', 'effect_instance_upsert'],
      $effect_kinds
    );
  }

}
