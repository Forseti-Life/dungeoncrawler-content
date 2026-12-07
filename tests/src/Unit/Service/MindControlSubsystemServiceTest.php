<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\MindControlSubsystemService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group mind_control
 */
class MindControlSubsystemServiceTest extends UnitTestCase {

  public function testCommandMapsToExistingActorHarnessActions(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 12,
      'source_id' => 'caster',
      'definition_id' => 'spell-command',
      'value_payload' => [
        'kind' => 'mind_control_action',
        'command' => 'approach',
        'required_actions' => 1,
        'remaining_actions' => 1,
        'blocks_delay' => TRUE,
        'blocks_reactions' => TRUE,
      ],
    ]]);
    $service = new MindControlSubsystemService($lifecycle);

    $directive = $service->activeDirective('target');

    $this->assertSame(['stride'], $directive['allowed_actions']);
    $this->assertSame(
      'toward_source',
      $directive['forced_parameters']['movement_relation']
    );
    $this->assertSame(
      'caster',
      $directive['forced_parameters']['movement_target_ref']
    );
    $this->assertFalse(
      $service->validateIntent('target', 'delay', [])['valid']
    );
    $this->assertTrue(
      $service->validateIntent('target', 'stride', [])['valid']
    );
  }

  public function testCommandRejectsMovementInWrongDirection(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 12,
      'source_id' => 'caster',
      'definition_id' => 'spell-command',
      'value_payload' => [
        'kind' => 'mind_control_action',
        'command' => 'approach',
        'required_actions' => 1,
        'remaining_actions' => 1,
      ],
    ]]);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'position_q' => 2,
        'position_r' => 0,
      ]],
    ]);
    $service = new MindControlSubsystemService($lifecycle, $store);

    $result = $service->validateIntent(
      'target',
      'stride',
      ['to_hex' => ['q' => 3, 'r' => 0]],
      ['encounter_id' => 9]
    );

    $this->assertFalse($result['valid']);
    $this->assertStringContainsString('direction', $result['error']);
  }

  public function testCompletingCriticalFailureCommandConsumesOneRequiredAction(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 12,
      'source_id' => 'caster',
      'definition_id' => 'spell-command',
      'value_payload' => [
        'kind' => 'mind_control_action',
        'command' => 'stand',
        'required_actions' => 3,
        'remaining_actions' => 3,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('incrementTargetEffectPayloadNumber')
      ->with(
        'participant',
        'target',
        'spell-command',
        'remaining_actions',
        -1.0
      )
      ->willReturn([
        'value_payload' => [
          'remaining_actions' => 2,
        ],
      ]);
    $service = new MindControlSubsystemService($lifecycle);

    $result = $service->completeAction('target');

    $this->assertFalse($result['completed']);
    $this->assertSame(2, $result['remaining_actions']);
  }

  public function testRepeatedCompulsionResetsAtNextTurn(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 14,
      'definition_id' => 'spell-charitable-urge',
      'value_payload' => [
        'kind' => 'mind_control_action',
        'allowed_actions' => ['gift_item'],
        'required_actions' => 1,
        'remaining_actions' => 0,
        'repeat_each_turn' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('setTargetEffectPayloadNumber')
      ->with(
        'participant',
        'target',
        'spell-charitable-urge',
        'remaining_actions',
        1.0
      )
      ->willReturn([
        'value_payload' => ['remaining_actions' => 1],
      ]);
    $service = new MindControlSubsystemService($lifecycle);

    $result = $service->startTurn('target');

    $this->assertSame(1, $result['value_payload']['remaining_actions']);
  }

  public function testTreasureCompulsionAdaptsToHarnessDirective(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 8,
      'definition_id' => 'spell-phantasmal-treasure',
      'value_payload' => [
        'kind' => 'treasure_focus_compulsion',
        'treasure_hex' => ['q' => 3, 'r' => 2],
      ],
    ]]);
    $service = new MindControlSubsystemService($lifecycle);

    $directive = $service->activeDirective('target');

    $this->assertSame(
      ['stride', 'interact', 'talk'],
      $directive['allowed_actions']
    );
    $this->assertSame(
      ['q' => 3, 'r' => 2],
      $directive['forced_parameters']['required_target_hex']
    );
  }

}
