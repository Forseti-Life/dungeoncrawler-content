<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\EffectTargetAdapterRegistryService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\Tests\UnitTestCase;
use Drupal\Core\Database\Connection;

/**
 * @group dungeoncrawler_content
 * @group reaction
 */
class ProtectCompanionReactionTest extends UnitTestCase {

  public function testLifeBlockReducesCompanionDamageEndsSpellAndGrantsImmunity(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'instance_id' => 99,
      'id' => 99,
      'definition_id' => 'spell-protect-companion-reaction',
      'source_id' => 'caster',
      'target_scope_type' => 'participant',
      'target_scope_id' => 'caster',
      'value_payload' => [
        'kind' => 'protect_companion_reaction',
        'protected_target_ref' => 'eidolon',
        'damage_reduction' => 10,
        'caster_hp_loss' => 5,
        'end_definitions' => ['spell-protect-companion-ac'],
      ],
    ]]);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new \Drupal\dungeoncrawler_content\Service\EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $lifecycle->expects($this->once())
      ->method('grantTargetEffect')
      ->willReturn(['effect_instance_id' => 'immunity-1']);
    $lifecycle->method('expireTargetEffectDefinition')->willReturn(1);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(99)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $database = $this->createMock(Connection::class);
    $statement = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fetchAssoc'])
      ->getMock();
    $statement->method('fetchAssoc')->willReturnOnConsecutiveCalls(
      [
        'id' => 1,
        'entity_id' => 'caster',
      ],
      [
        'id' => 2,
        'entity_id' => 'eidolon',
      ]
    );
    $select = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'execute'])
      ->getMock();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database->method('select')->willReturn($select);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
      ], [
        'id' => 2,
        'entity_id' => 'eidolon',
      ]],
    ]);
    $handler = new class(
      $database,
      $this->createMock(HPManager::class),
      $store,
      $this->createMock(ConditionManager::class),
      $modifier,
      $lifecycle
    ) extends ReactionHandler {
      public array $batches = [];

      public function __construct(
        Connection $database,
        HPManager $hp,
        CombatEncounterStore $store,
        ConditionManager $conditions,
        CombatEffectModifierService $modifier,
        EffectLifecycleService $lifecycle
      ) {
        parent::__construct(
          $database,
          new CombatCalculator(),
          $hp,
          $store,
          new NumberGenerationService(),
          $conditions,
          NULL,
          NULL,
          NULL,
          $modifier,
          $lifecycle
        );
      }

      protected function applyReactionMutationBatch(
        int $source_participant_id,
        int $target_participant_id,
        int $encounter_id,
        array $mutations,
        string $action_id
      ): array {
        $this->batches[] = [
          $source_participant_id,
          $target_participant_id,
          $encounter_id,
          $mutations,
          $action_id,
        ];
        return ['target_results' => [[
          'mutations' => [$mutations[0]],
        ]]];
      }
    };
    $method = new \ReflectionMethod($handler, 'processLifeBlock');
    $method->setAccessible(TRUE);

    $result = $method->invoke(
      $handler,
      1,
      [
        'damage' => 18,
        'damage_type' => 'slashing',
        'target_id' => 2,
        'target_entity_id' => 'eidolon',
      ],
      9
    );

    $this->assertSame('life_block', $result['type']);
    $this->assertSame(18, $result['incoming_damage']);
    $this->assertSame(10, $result['damage_reduction']);
    $this->assertSame(5, $result['caster_hp_loss']);
    $this->assertSame(1, $result['ended_effects']
      ['spell-protect-companion-ac']);
    $this->assertCount(2, $handler->batches);
    $this->assertSame(10, $handler->batches[0][3][0]['amount']);
    $this->assertSame(
      5,
      $handler->batches[1][3][0]['components'][0]['amount']
    );
  }

}
