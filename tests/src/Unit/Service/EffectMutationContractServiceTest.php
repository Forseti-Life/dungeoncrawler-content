<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AoeTargetSelectionService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectMutationContractServiceTest extends UnitTestCase {

  public function testValidatesMixedScopeMutationBatch(): void {
    $service = new EffectMutationContractService();
    $batch = $service->validateResolvedBatch([
      'action_id' => 'fireball',
      'source' => ['scope' => 'participant', 'id' => 'caster-1'],
      'targets' => [
        [
          'target' => ['scope' => 'participant', 'id' => 'enemy-1'],
          'mutations' => [[
            'kind' => 'damage',
            'components' => [[
              'amount' => 14,
              'damage_type' => 'fire',
            ]],
          ]],
        ],
        [
          'target' => ['scope' => 'hex', 'id' => '3:4'],
          'mutations' => [[
            'kind' => 'terrain_overlay',
            'overlay' => 'fire',
          ]],
        ],
        [
          'target' => ['scope' => 'item', 'id' => 'item-44'],
          'mutations' => [[
            'kind' => 'broken_state',
            'broken' => TRUE,
          ]],
        ],
      ],
    ]);
    $this->assertSame('participant', $batch['targets'][0]['target']['scope']);
    $this->assertSame('hex', $batch['targets'][1]['target']['scope']);
    $this->assertSame('item', $batch['targets'][2]['target']['scope']);
  }

  public function testRejectsUnsupportedMutationForTargetScope(): void {
    $service = new EffectMutationContractService();
    $this->expectException(\RuntimeException::class);
    $service->validateResolvedBatch([
      'action_id' => 'bad-effect',
      'source' => ['scope' => 'participant', 'id' => 'actor-1'],
      'targets' => [[
        'target' => ['scope' => 'hex', 'id' => '1:2'],
        'mutations' => [[
          'kind' => 'damage',
          'components' => [['amount' => 4, 'damage_type' => 'fire']],
        ]],
      ]],
    ]);
  }

  public function testValidatesInteractiveSelectionConfirmationAndRevision(): void {
    $service = new EffectMutationContractService();
    $session = $service->validateSelectionSession([
      'selection_id' => 'selection-1',
      'action_id' => 'burning-hands',
      'status' => 'awaiting_target_selection',
      'actor_id' => 'caster-1',
      'revision' => 3,
      'selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 2,
        'allowed_scopes' => ['participant', 'item'],
      ],
      'candidate_targets' => [
        [
          'scope' => 'participant',
          'id' => 'enemy-1',
          'selectable' => TRUE,
        ],
        [
          'scope' => 'item',
          'id' => 'item-1',
          'selectable' => TRUE,
        ],
        [
          'scope' => 'hex',
          'id' => '2:3',
          'selectable' => TRUE,
        ],
      ],
    ]);
    $confirmed = $service->validateSelectionConfirmation([
      'selection_id' => 'selection-1',
      'revision' => 3,
      'targets' => [
        ['scope' => 'participant', 'id' => 'enemy-1'],
        ['scope' => 'item', 'id' => 'item-1'],
      ],
    ], $session);
    $this->assertCount(2, $confirmed);
    $this->assertFalse($session['candidate_targets'][2]['selectable']);

    $this->expectException(\RuntimeException::class);
    $service->validateSelectionConfirmation([
      'selection_id' => 'selection-1',
      'revision' => 2,
      'targets' => [['scope' => 'participant', 'id' => 'enemy-1']],
    ], $session);
  }

  public function testAoeSelectionLifecycleUsesOneCanonicalSession(): void {
    $selection = new AoeTargetSelectionService(
      new EffectMutationContractService()
    );
    $game = ['turn' => ['actor_id' => 'caster-1']];
    $session = $selection->open($game, [
      'selection_id' => 'selection-2',
      'actor_id' => 'caster-1',
      'action_id' => 'fireball',
      'status' => 'awaiting_target_selection',
      'revision' => 1,
      'selection_policy' => [
        'mode' => 'choose_exactly',
        'minimum' => 1,
        'maximum' => 1,
        'allowed_scopes' => ['participant'],
      ],
      'candidate_targets' => [[
        'scope' => 'participant',
        'id' => 'enemy-2',
        'selectable' => TRUE,
      ]],
    ]);
    $this->assertSame(
      'awaiting_target_selection',
      $session['status']
    );
    $targets = $selection->confirm($game, [
      'selection_id' => 'selection-2',
      'actor_id' => 'caster-1',
      'revision' => 1,
      'targets' => [['scope' => 'participant', 'id' => 'enemy-2']],
    ]);
    $this->assertCount(1, $targets);
    $this->assertSame(
      'confirmed',
      $game['effect_target_selections']['selection-2']['status']
    );
  }

}
