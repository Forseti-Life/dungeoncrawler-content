<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\QuestTaskObjectiveBindingValidator;
use Drupal\dungeoncrawler_content\Service\Generation\ReceiptObjectBindingIndex;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-035a quest task/objective binding validator.
 */
#[Group('dungeoncrawler_content')]
final class QuestTaskObjectiveBindingValidatorTest extends UnitTestCase {

  public function testResolvesValidDraftDeterministicallyWithoutMutatingInputs(): void {
    $validator = new QuestTaskObjectiveBindingValidator();
    $index = $this->index();
    $draft = [
      'objects' => [
        'items' => [
          'generation_specs' => [
            ['item_id' => 'potion-heal'],
          ],
        ],
      ],
      'process_flow' => [
        'quest_defaults' => [
          'quest_metadata' => [
            'prerequisites' => [
              'level_min' => 1,
              'level_max' => 5,
              'completed_quests' => ['prior-quest'],
              'reputation' => [
                ['institution' => 'town-guard', 'minimum' => 5],
              ],
              'items' => [
                ['item_id' => 'potion-heal', 'quantity' => 2],
              ],
            ],
          ],
        ],
        'tasks' => [
          ['task_id' => 'q1'],
        ],
      ],
      'objectives' => [
        [
          'task_id' => 'q1',
          'objective_id' => 'obj-collect',
          'type' => 'collect',
          'item' => 'potion-heal',
          'location' => 'room-001',
          'required' => 2,
          'completion_criteria' => [
            'kind' => 'count',
            'metric' => 'items_collected',
            'description' => 'Collect two potions.',
            'target_count' => 2,
          ],
        ],
        [
          'objective_id' => 'obj-kill',
          'type' => 'kill',
          'target' => 'inst-a',
          'location' => 'dungeon-plan-001',
          'required' => 1,
        ],
        [
          'objective_id' => 'obj-interact',
          'type' => 'interact',
          'target' => 'inst-a',
          'requires_check' => 'request',
        ],
        [
          'objective_id' => 'obj-explore',
          'type' => 'explore',
          'location' => 'district-abc',
        ],
        [
          'objective_id' => 'obj-escort',
          'type' => 'escort',
          'destination' => 'room-003',
          'target' => 'inst-b',
          'npc_id' => 'inst-a',
        ],
        [
          'objective_id' => 'obj-composite',
          'type' => 'composite',
          'completion_criteria' => [
            'kind' => 'all_children',
            'metric' => 'all_children',
            'description' => 'Complete all children.',
          ],
          'children' => [
            [
              'objective_id' => 'obj-child',
              'type' => 'investigate',
              'target' => 'item-inst-1',
              'required' => 1,
            ],
          ],
        ],
      ],
    ];
    $draft_before = $draft;
    $index_before = $index;

    $result = $validator->validate($draft, $index);

    $this->assertSame(QuestTaskObjectiveBindingValidator::SCHEMA_VERSION, $result['schema_version']);
    $this->assertSame('ready', $result['status']);
    $this->assertSame(1, $result['task_count']);
    $this->assertSame(7, $result['objective_count']);
    $this->assertSame([], $result['unresolved']);
    $this->assertSame([], $result['issues']);
    $this->assertSame($draft_before, $draft);
    $this->assertSame($index_before, $index);
    $this->assertSame($result, $validator->validate($draft, $index));

    $this->assertSame([
      'task_id' => 'q1',
      'objective_id' => NULL,
      'field' => 'prerequisites.items',
      'type' => 'item',
      'id' => 'potion-heal',
      'kind' => 'item_definition',
      'source' => 'item_placements',
    ], $result['resolved'][0]);
    $this->assertContains([
      'task_id' => 'q1',
      'objective_id' => 'obj-collect',
      'field' => 'item',
      'type' => 'item',
      'id' => 'potion-heal',
      'kind' => 'item_definition',
      'source' => 'item_placements',
    ], $result['resolved']);
    $this->assertContains([
      'task_id' => 'q1',
      'objective_id' => 'obj-explore',
      'field' => 'location',
      'type' => 'district',
      'id' => 'district-abc',
      'kind' => 'district',
      'source' => 'district_generation_receipt',
    ], $result['resolved']);
    $this->assertContains([
      'task_id' => 'q1',
      'objective_id' => 'obj-kill',
      'field' => 'target',
      'type' => 'actor',
      'id' => 'inst-a',
      'kind' => 'actor_placement',
      'source' => 'actor_placements',
    ], $result['resolved']);
    $this->assertContains([
      'task_id' => 'q1',
      'objective_id' => 'obj-kill',
      'field' => 'location',
      'type' => 'dungeon',
      'id' => 'dungeon-plan-001',
      'kind' => 'dungeon',
      'source' => 'dungeon_receipt',
    ], $result['resolved']);
    $this->assertSame([
      'schema_version' => ReceiptObjectBindingIndex::SCHEMA_VERSION,
      'basis' => ReceiptObjectBindingIndex::BASIS,
      'receipt_id' => 'receipt-001',
      'district_id' => 'district-abc',
    ], $result['source']);
    $this->assertSame([
      'pure_validator' => TRUE,
      'generation_invoked' => FALSE,
      'published' => FALSE,
      'database_mutated' => FALSE,
      'model_invoked' => FALSE,
    ], $result['evidence']);

    $single = $validator->validate([
      'objective_id' => 'obj-single',
      'type' => 'explore',
      'location' => 'room-001',
    ], $index);
    $this->assertSame('ready', $single['status']);
    $this->assertSame(1, $single['task_count']);
    $this->assertSame('quest', $single['resolved'][0]['task_id']);
    $this->assertSame('room_generation', $single['resolved'][0]['source']);
  }

  public function testReportsExplicitUnresolvedAndAmbiguousBindings(): void {
    $validator = new QuestTaskObjectiveBindingValidator();
    $index = $this->index();

    $result = $validator->validate([
      'process_flow' => [
        'tasks' => [
          [
            'task_id' => 'q1',
            'quest_metadata' => [
              'prerequisites' => [
                'items' => [
                  ['item_id' => 'item-missing', 'quantity' => 1],
                  ['item_id' => 'potion-heal', 'quantity' => 1],
                ],
              ],
            ],
          ],
        ],
      ],
      'objectives' => [
        [
          'objective_id' => 'obj-item',
          'type' => 'collect',
          'item' => 'item-missing',
          'required' => 1,
        ],
        [
          'objective_id' => 'obj-actor',
          'type' => 'kill',
          'target' => 'actor-missing',
          'required' => 1,
        ],
        [
          'objective_id' => 'obj-room',
          'type' => 'explore',
          'location' => 'room-999',
        ],
        [
          'objective_id' => 'obj-absent',
          'type' => 'interact',
        ],
        [
          'objective_id' => 'obj-unbound-definition',
          'type' => 'investigate',
          'target' => 'wolf',
          'required' => 1,
        ],
      ],
    ], $index);

    $this->assertSame('unresolved', $result['status']);
    $this->assertSame([], $result['issues']);
    $this->assertSame([
      [
        'task_id' => 'q1',
        'objective_id' => NULL,
        'field' => 'prerequisites.items',
        'type' => 'item',
        'id' => 'item-missing',
        'reason' => 'binding_missing',
      ],
      [
        'task_id' => 'q1',
        'objective_id' => 'obj-item',
        'field' => 'item',
        'type' => 'item',
        'id' => 'item-missing',
        'reason' => 'binding_missing',
      ],
      [
        'task_id' => 'q1',
        'objective_id' => 'obj-actor',
        'field' => 'target',
        'type' => 'actor',
        'id' => 'actor-missing',
        'reason' => 'binding_missing',
      ],
      [
        'task_id' => 'q1',
        'objective_id' => 'obj-room',
        'field' => 'location',
        'type' => 'room',
        'id' => 'room-999',
        'reason' => 'binding_missing',
      ],
      [
        'task_id' => 'q1',
        'objective_id' => 'obj-absent',
        'field' => 'target',
        'type' => 'actor',
        'id' => NULL,
        'reason' => 'binding_missing',
      ],
      [
        'task_id' => 'q1',
        'objective_id' => 'obj-unbound-definition',
        'field' => 'target',
        'type' => 'actor',
        'id' => 'wolf',
        'reason' => 'binding_ambiguous',
      ],
    ], $result['unresolved']);
    $this->assertCount(1, $result['resolved']);
    $this->assertSame('potion-heal', $result['resolved'][0]['id']);

    $ambiguous_index = $index;
    $ambiguous_index['bindings']['room']['room-001'][] = $ambiguous_index['bindings']['room']['room-001'][0];
    $ambiguous = $validator->validate([
      'objective_id' => 'obj-room',
      'type' => 'explore',
      'location' => 'room-001',
    ], $ambiguous_index);

    $this->assertSame('unresolved', $ambiguous['status']);
    $this->assertSame([
      [
        'task_id' => 'quest',
        'objective_id' => 'obj-room',
        'field' => 'location',
        'type' => 'room',
        'id' => 'room-001',
        'reason' => 'binding_ambiguous',
      ],
    ], $ambiguous['unresolved']);
  }

  public function testReportsInvalidObjectiveCompletionAndPrerequisiteSemantics(): void {
    $validator = new QuestTaskObjectiveBindingValidator();
    $draft = [
      'objects' => [
        'items' => [
          'generation_specs' => [
            ['item_id' => 'potion-heal'],
          ],
        ],
      ],
      'process_flow' => [
        'tasks' => [
          [
            'task_id' => 'q1',
            'quest_metadata' => [
              'prerequisites' => [
                'unknown_key' => TRUE,
                'level_min' => 5,
                'level_max' => 3,
                'completed_quests' => ['q1', ''],
                'reputation' => [
                  ['institution' => 'town-guard', 'minimum' => 'five'],
                ],
                'items' => [
                  ['item_id' => 'item-inst-1', 'quantity' => 1],
                  ['item_id' => 'potion-heal', 'quantity' => 0],
                  ['item_id' => 'potion-heal', 'quantity' => 1, 'extra' => TRUE],
                ],
              ],
            ],
          ],
        ],
      ],
      'objectives' => [
        [
          'type' => 'explore',
          'location' => 'room-001',
        ],
        [
          'objective_id' => 'obj-collect',
          'type' => 'collect',
          'item' => 'potion-heal',
          'target' => 'inst-a',
          'location' => 'room-001',
          'location_type' => 'actor',
          'required' => 0,
          'kind' => 'flag',
          'completion_criteria' => [
            'kind' => 'count',
            'metric' => '',
            'description' => '',
            'target_count' => 0,
            'required_value' => TRUE,
            'unexpected' => TRUE,
          ],
        ],
        [
          'objective_id' => 'obj-collect',
          'type' => 'collect',
          'item' => 'potion-heal',
          'required' => 1,
        ],
        [
          'objective_id' => 'obj-kind',
          'type' => 'kill',
          'target' => 'inst-a',
          'required' => 1,
          'kind' => 'weird',
        ],
        [
          'objective_id' => 'obj-check',
          'type' => 'interact',
          'target' => ['inst-a'],
          'requires_check' => 'roll',
        ],
        [
          'objective_id' => 'obj-check-flag',
          'type' => 'explore',
          'location' => 'room-001',
          'requires_check' => 'request',
        ],
        [
          'objective_id' => 'obj-check-target',
          'type' => 'interact',
          'requires_check' => 'request',
        ],
        [
          'objective_id' => 'obj-composite',
          'type' => 'composite',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'all_children',
            'description' => 'Complete all children.',
            'required_value' => 'yes',
            'target_count' => 2,
          ],
        ],
        [
          'objective_id' => 'obj-children',
          'type' => 'explore',
          'location' => 'room-001',
          'children' => [
            ['objective_id' => 'obj-children', 'type' => 'explore', 'location' => 'room-001'],
          ],
        ],
        [
          'objective_id' => 'obj-bad-children',
          'type' => 'escort',
          'destination' => 'room-003',
          'children' => ['not-an-object'],
        ],
        [
          'objective_id' => 'obj-cycle',
          'type' => 'composite',
          'completion_criteria' => [
            'kind' => 'all_children',
            'metric' => 'all_children',
            'description' => 'Complete all children.',
          ],
          'children' => [
            [
              'objective_id' => 'obj-cycle',
              'type' => 'explore',
              'location' => 'room-001',
            ],
          ],
        ],
        [
          'objective_id' => 'obj-bad-kind',
          'type' => 'unknown_type',
        ],
      ],
    ];
    $index = $this->index();

    $result = $validator->validate($draft, $index);

    $this->assertSame('invalid', $result['status']);
    $this->assertSame($result, $validator->validate($draft, $index));
    $codes = array_column($result['issues'], 'code');
    foreach ([
      'prerequisite_key_unknown',
      'prerequisite_level_range_invalid',
      'prerequisite_completed_quest_self',
      'prerequisite_completed_quests_invalid',
      'prerequisite_reputation_invalid',
      'prerequisite_item_invalid',
      'prerequisite_item_unknown',
      'objective_id_required',
      'objective_id_duplicate',
      'objective_type_invalid',
      'objective_field_not_supported',
      'objective_target_type_invalid',
      'objective_target_id_invalid',
      'requires_check_invalid',
      'requires_check_not_allowed',
      'requires_check_target_required',
      'objective_kind_invalid',
      'objective_kind_mismatch',
      'count_required_invalid',
      'completion_kind_mismatch',
      'completion_metric_required',
      'completion_description_required',
      'completion_target_count_invalid',
      'completion_required_value_not_allowed',
      'completion_criteria_key_unknown',
      'completion_target_count_not_allowed',
      'completion_required_value_invalid',
      'composite_completion_kind_invalid',
      'composite_children_required',
      'children_not_supported',
      'objective_child_invalid',
      'objective_children_cycle',
    ] as $expected_code) {
      $this->assertContains($expected_code, $codes, 'Missing issue code ' . $expected_code);
    }
    $inspect = array_values(array_filter(
      $result['issues'],
      static fn(array $issue): bool => $issue['code'] === 'prerequisite_item_unknown'
    ));
    $this->assertSame('tasks.q1.prerequisites.items[0].item_id', $inspect[0]['path']);
    $this->assertSame('tasks.q1.objectives.obj-collect.target', array_values(array_filter(
      $result['issues'],
      static fn(array $issue): bool => $issue['code'] === 'objective_field_not_supported'
    ))[0]['path']);

    $level_invalid = $validator->validate([
      'process_flow' => ['tasks' => [['task_id' => 'q1']]],
      'prerequisites' => ['level_min' => 21, 'items' => 'not-a-list'],
      'objectives' => [['objective_id' => 'o1', 'type' => 'explore', 'location' => 'room-001']],
    ], $this->index());
    $this->assertSame('invalid', $level_invalid['status']);
    $invalid_codes = array_column($level_invalid['issues'], 'code');
    $this->assertContains('prerequisite_level_invalid', $invalid_codes);
    $this->assertContains('prerequisite_items_invalid', $invalid_codes);
  }

  public function testRejectsMalformedDraftAndIndexShapes(): void {
    $validator = new QuestTaskObjectiveBindingValidator();
    $index = $this->index();

    $this->assertThrows(
      static fn() => $validator->validate([], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_invalid'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['objective_id' => 'o1', 'type' => 'explore', 'location' => 'room-001'], ['schema_version' => 'unknown']),
      \InvalidArgumentException::class,
      'quest_task_binding_index_invalid'
    );
    $missing_type = $index;
    unset($missing_type['bindings']['h14']);
    $this->assertThrows(
      static fn() => $validator->validate(['objective_id' => 'o1', 'type' => 'explore', 'location' => 'room-001'], $missing_type),
      \InvalidArgumentException::class,
      'quest_task_binding_index_invalid:h14'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['process_flow' => ['tasks' => []]], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_invalid'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['process_flow' => ['tasks' => ['bad']]], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_task_invalid'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['process_flow' => ['tasks' => [[]]]], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_task_id_required'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['process_flow' => ['tasks' => [
        ['task_id' => 'q1'],
        ['task_id' => 'q1'],
      ]]], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_task_id_duplicate:q1'
    );
    $this->assertThrows(
      static fn() => $validator->validate([
        'process_flow' => ['tasks' => [['task_id' => 'q1'], ['task_id' => 'q2']]],
        'objectives' => [['objective_id' => 'o1', 'type' => 'explore', 'location' => 'room-001']],
      ], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_objective_task_missing'
    );
    $this->assertThrows(
      static fn() => $validator->validate([
        'process_flow' => ['tasks' => [['task_id' => 'q1']]],
        'objectives' => [['task_id' => 'q9', 'objective_id' => 'o1', 'type' => 'explore', 'location' => 'room-001']],
      ], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_objective_task_unknown:q9'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['objectives' => 'bad'], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_objectives_invalid'
    );
    $this->assertThrows(
      static fn() => $validator->validate(['objectives' => ['bad']], $index),
      \InvalidArgumentException::class,
      'quest_task_draft_objective_invalid'
    );
  }

  private function assertThrows(callable $callback, string $class, string $message): void {
    try {
      $callback();
      $this->fail('Expected ' . $class . ' with message ' . $message);
    }
    catch (\Throwable $e) {
      $this->assertSame($class, $e::class);
      $this->assertSame($message, $e->getMessage());
    }
  }

  /**
   * @return array<string,mixed>
   */
  private function index(): array {
    $service = new ReceiptObjectBindingIndex();
    return $service->build([
      'receipt' => [
        'schema_version' => 'district-generation-receipt-v1',
        'receipt_id' => 'receipt-001',
        'district_id' => 'district-abc',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'profile_id' => 'forest_cave',
      ],
    ], $this->sources());
  }

  /**
   * @return array<string,mixed>
   */
  private function sources(): array {
    return [
      'room_generation' => [
        'rooms' => [
          [
            'index' => 0,
            'role' => 'entry',
            'reused' => TRUE,
            'generated' => FALSE,
            'room_version' => [
              'room_id' => 'room-001',
              'room_version_id' => 'roomv-001',
              'version' => '3',
            ],
          ],
          [
            'index' => 1,
            'role' => 'loot',
            'reused' => FALSE,
            'generated' => TRUE,
            'room_version' => [
              'room_id' => 'room-002',
              'room_version_id' => 'runtime-room-002',
              'version' => '1',
            ],
          ],
        ],
      ],
      'dungeon_receipt' => [
        'mode' => 'simulated',
        'draft_id' => 'draft-001',
        'dungeon_id' => 'dungeon-plan-001',
        'room_versions' => [
          ['room_id' => 'room-003', 'version_id' => 'roomv-003', 'version' => NULL, 'role' => 'boss'],
        ],
      ],
      'actor_placements' => [
        'placements' => [
          [
            'instance_key' => 'inst-a',
            'actor_id' => 'wolf',
            'version' => '1.0',
            'level' => 1,
            'h3_index' => '89283082803ffff',
          ],
          [
            'instance_key' => 'inst-b',
            'actor_id' => 'wolf',
            'version' => '1.0',
            'level' => 1,
            'h3_index' => '8928308280bffff',
          ],
        ],
      ],
      'item_placements' => [
        'placements' => [
          [
            'schema_version' => 'room-placement-v1',
            'instance_id' => 'item-inst-1',
            'definition_ref' => ['family' => 'item', 'definition_id' => 'potion-heal', 'version' => '1'],
            'room_id' => 'room-001',
            'anchor_hex' => ['q' => 1, 'r' => 2],
            'h3_index_res14' => '89283082807ffff',
            'status' => 'planned',
          ],
        ],
      ],
    ];
  }

}
