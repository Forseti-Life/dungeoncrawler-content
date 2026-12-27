<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDungeonLayoutPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\DungeonCommandPlanApplier;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-023 canonical dungeon command-plan applier.
 */
#[Group('dungeoncrawler_content')]
final class DungeonCommandPlanApplierTest extends UnitTestCase {

  private const DRAFT_ID = '11111111-1111-4111-8111-111111111111';
  private const ENTRANCE_VERSION = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
  private const GOAL_VERSION = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
  private const ENTRANCE_PLACEMENT = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
  private const GOAL_PLACEMENT = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
  private const BASE_REVISION = 3;

  private function plan(): array {
    return [
      'schema_version' => 'editor-generation-plan-v1',
      'generation_type' => 'dungeon_layout',
      'seed' => 42,
      'metadata' => ['generated_by' => ['origin' => 'test']],
      'selected_rooms' => [
        [
          'room_id' => 'entrance-hall',
          'version_id' => self::ENTRANCE_VERSION,
          'version' => '1.0.0',
          'role' => 'entrance',
        ],
        [
          'room_id' => 'goal-vault',
          'version_id' => self::GOAL_VERSION,
          'version' => '1.0.1',
          'role' => 'goal',
        ],
      ],
      'validation' => ['is_valid' => TRUE, 'findings' => []],
      'command_plan' => [
        'schema_version' => 'editor-gm-command-plan-v1',
        'draft_id' => self::DRAFT_ID,
        'base_revision' => self::BASE_REVISION,
        'steps' => [
          [
            'step' => 1,
            'command_type' => 'place_room',
            'payload' => [
              'placement_id' => self::ENTRANCE_PLACEMENT,
              'room_id' => 'entrance-hall',
              'version_id' => self::ENTRANCE_VERSION,
              'origin' => ['q' => 0, 'r' => 0],
              'rotation_steps' => 0,
              'label' => 'entrance',
            ],
            'rationale' => 'Place the entrance.',
          ],
          [
            'step' => 2,
            'command_type' => 'link_ports',
            'payload' => [
              'from' => ['placement_id' => self::ENTRANCE_PLACEMENT, 'port_id' => 'exit'],
              'to' => ['placement_id' => self::GOAL_PLACEMENT, 'port_id' => 'entry'],
              'kind' => 'door',
              'direction' => 'bidirectional',
              'default_state' => 'closed',
            ],
            'rationale' => 'Seal the exit to the goal.',
          ],
          [
            'step' => 3,
            'command_type' => 'place_room',
            'payload' => [
              'placement_id' => self::GOAL_PLACEMENT,
              'room_id' => 'goal-vault',
              'version_id' => self::GOAL_VERSION,
              'origin' => ['q' => 1, 'r' => 0],
              'rotation_steps' => 2,
              'label' => 'goal',
            ],
            'rationale' => 'Place the goal.',
          ],
        ],
      ],
      'preview_summary' => ['placement_count' => 2, 'port_link_count' => 1],
    ];
  }

  private function expectedEnvelopes(array $plan): array {
    $layout = new CanonicalDungeonLayoutPlanService($this->createMock(CanonicalGenerationService::class));
    return $layout->envelopesFromSteps(
      $plan['command_plan']['steps'],
      $plan['command_plan']['base_revision'],
      $plan['seed'],
      $plan['command_plan']['draft_id'],
    );
  }

  private function simulation(array $plan, array $commands): array {
    return [
      'schema_version' => 'dungeon-editor-simulation-v1',
      'draft_id' => $plan['command_plan']['draft_id'],
      'base_revision' => $plan['command_plan']['base_revision'],
      'projected_revision' => $plan['command_plan']['base_revision'] + count($commands),
      'applied' => [
        [
          'command_id' => $commands[0]['command_id'],
          'type' => 'place_room',
          'result_revision' => self::BASE_REVISION + 1,
          'placement_id' => self::ENTRANCE_PLACEMENT,
        ],
        [
          'command_id' => $commands[1]['command_id'],
          'type' => 'link_ports',
          'result_revision' => self::BASE_REVISION + 2,
          'placement_id' => NULL,
        ],
        [
          'command_id' => $commands[2]['command_id'],
          'type' => 'place_room',
          'result_revision' => self::BASE_REVISION + 3,
          'placement_id' => self::GOAL_PLACEMENT,
        ],
      ],
      'rejected' => NULL,
      'dungeon' => [
        'room_placements' => [
          [
            'placement_id' => self::ENTRANCE_PLACEMENT,
            'room_id' => 'entrance-hall',
            'version_id' => self::ENTRANCE_VERSION,
          ],
          [
            'placement_id' => self::GOAL_PLACEMENT,
            'room_id' => 'goal-vault',
            'version_id' => self::GOAL_VERSION,
          ],
        ],
        'port_links' => [['link_id' => 'link-one']],
      ],
      'validation' => ['is_valid' => TRUE, 'findings' => []],
    ];
  }

  public function testSimulatedPlanReturnsReceiptWithoutApplying(): void {
    $plan = $this->plan();
    $expected = $this->expectedEnvelopes($plan);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->with(
        self::DRAFT_ID,
        $this->callback(function (array $commands) use ($expected): bool {
          $this->assertCount(3, $commands);
          foreach ($commands as $index => $command) {
            $this->assertSame($expected[$index]['command_id'], $command['command_id']);
            $this->assertSame($expected[$index]['expected_revision'], $command['expected_revision']);
            $this->assertSame($expected[$index]['type'], $command['type']);
            $this->assertSame($expected[$index]['payload'], $command['payload']);
            $this->assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_RFC3339, $command['issued_at']));
          }
          return TRUE;
        }),
        'editing',
      )
      ->willReturnCallback(fn(string $draft_id, array $commands): array => $this->simulation($plan, $commands));
    $editor->expects($this->never())->method('applyCommands');
    $editor->expects($this->never())->method('applyCommand');
    $editor->expects($this->never())->method('publish');

    $receipt = (new DungeonCommandPlanApplier($editor))->simulatePlan($plan);

    $this->assertSame(DungeonCommandPlanApplier::SCHEMA_VERSION, $receipt['schema_version']);
    $this->assertSame(DungeonCommandPlanApplier::BASIS, $receipt['basis']);
    $this->assertSame('simulation', $receipt['mode']);
    $this->assertSame(self::DRAFT_ID, $receipt['draft_id']);
    $this->assertSame(self::BASE_REVISION, $receipt['base_revision']);
    $this->assertSame(self::BASE_REVISION, $receipt['result_revision']);
    $this->assertSame(6, $receipt['projected_revision']);
    $this->assertSame(3, $receipt['command_count']);
    $this->assertSame(3, $receipt['simulated_count']);
    $this->assertSame(0, $receipt['applied_count']);
    $this->assertSame([
      [
        'room_id' => 'entrance-hall',
        'version_id' => self::ENTRANCE_VERSION,
        'version' => '1.0.0',
        'role' => 'entrance',
      ],
      [
        'room_id' => 'goal-vault',
        'version_id' => self::GOAL_VERSION,
        'version' => '1.0.1',
        'role' => 'goal',
      ],
    ], $receipt['room_versions']);
    $this->assertSame([self::ENTRANCE_PLACEMENT, self::GOAL_PLACEMENT], $receipt['placement_ids']);
    $this->assertSame($expected[0]['command_id'], $receipt['placements'][0]['command_id']);
    $this->assertSame(3, $receipt['placements'][0]['expected_revision']);
    $this->assertSame(4, $receipt['placements'][0]['projected_revision']);
    $this->assertSame(5, $receipt['placements'][1]['expected_revision']);
    $this->assertSame(6, $receipt['placements'][1]['projected_revision']);
    $this->assertTrue($receipt['evidence']['expected_revisions_respected']);
    $this->assertFalse($receipt['evidence']['command_batch_atomic']);
    $this->assertFalse($receipt['evidence']['draft_mutated']);
    $this->assertFalse($receipt['evidence']['published']);
  }

  public function testAppliedPlanUsesOneAtomicBatchAndCapturesReceipt(): void {
    $plan = $this->plan();
    $expected = $this->expectedEnvelopes($plan);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->willReturnCallback(fn(string $draft_id, array $commands): array => $this->simulation($plan, $commands));
    $editor->expects($this->once())
      ->method('applyCommands')
      ->with(
        self::DRAFT_ID,
        $this->callback(function (array $commands) use ($expected): bool {
          $this->assertCount(3, $commands);
          foreach ($commands as $index => $command) {
            $this->assertSame($expected[$index]['command_id'], $command['command_id']);
            $this->assertSame(self::BASE_REVISION, $command['expected_revision']);
            $this->assertSame($expected[$index]['type'], $command['type']);
            $this->assertSame($expected[$index]['payload'], $command['payload']);
          }
          return TRUE;
        }),
      )
      ->willReturn([
        'applied_count' => 3,
        'result_revision' => self::BASE_REVISION + 1,
        'draft' => [
          'draft_id' => self::DRAFT_ID,
          'revision' => self::BASE_REVISION + 1,
          'dungeon' => [
            'room_placements' => [
              [
                'placement_id' => self::ENTRANCE_PLACEMENT,
                'room_id' => 'entrance-hall',
                'version_id' => self::ENTRANCE_VERSION,
              ],
              [
                'placement_id' => self::GOAL_PLACEMENT,
                'room_id' => 'goal-vault',
                'version_id' => self::GOAL_VERSION,
              ],
            ],
          ],
        ],
        'model' => [],
      ]);
    $editor->expects($this->never())->method('applyCommand');
    $editor->expects($this->never())->method('publish');

    $receipt = (new DungeonCommandPlanApplier($editor))->applyPlan($plan);

    $this->assertSame('apply', $receipt['mode']);
    $this->assertSame(self::BASE_REVISION, $receipt['base_revision']);
    $this->assertSame(self::BASE_REVISION, $receipt['expected_revision']);
    $this->assertSame(6, $receipt['projected_revision']);
    $this->assertSame(self::BASE_REVISION + 1, $receipt['result_revision']);
    $this->assertSame(3, $receipt['command_count']);
    $this->assertSame(3, $receipt['simulated_count']);
    $this->assertSame(3, $receipt['applied_count']);
    $this->assertSame([
      [
        'room_id' => 'entrance-hall',
        'version_id' => self::ENTRANCE_VERSION,
        'version' => '1.0.0',
        'role' => 'entrance',
      ],
      [
        'room_id' => 'goal-vault',
        'version_id' => self::GOAL_VERSION,
        'version' => '1.0.1',
        'role' => 'goal',
      ],
    ], $receipt['room_versions']);
    $this->assertSame([self::ENTRANCE_PLACEMENT, self::GOAL_PLACEMENT], $receipt['placement_ids']);
    $this->assertSame($expected[0]['command_id'], $receipt['placements'][0]['command_id']);
    $this->assertSame($expected[2]['command_id'], $receipt['placements'][1]['command_id']);
    $this->assertTrue($receipt['evidence']['plan_validated']);
    $this->assertTrue($receipt['evidence']['expected_revisions_respected']);
    $this->assertTrue($receipt['evidence']['command_batch_atomic']);
    $this->assertTrue($receipt['evidence']['simulation_preflight_passed']);
    $this->assertTrue($receipt['evidence']['draft_mutated']);
    $this->assertFalse($receipt['evidence']['published']);
  }

  public function testRevisionConflictStopsBeforeApplyingBatch(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->willThrowException(new \RuntimeException('revision_conflict'));
    $editor->expects($this->never())->method('applyCommands');
    $editor->expects($this->never())->method('publish');

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('revision_conflict');
    (new DungeonCommandPlanApplier($editor))->applyPlan($this->plan());
  }

  public function testRejectedSimulationStopsBeforeApplyingBatch(): void {
    $plan = $this->plan();
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->willReturnCallback(static function (string $draft_id, array $commands) use ($plan): array {
        $simulation = [
          'schema_version' => 'dungeon-editor-simulation-v1',
          'draft_id' => $plan['command_plan']['draft_id'],
          'base_revision' => $plan['command_plan']['base_revision'],
          'projected_revision' => $plan['command_plan']['base_revision'],
          'applied' => [],
          'rejected' => ['index' => 0, 'code' => 'placement_overlap', 'findings' => []],
          'dungeon' => ['room_placements' => []],
          'validation' => ['is_valid' => FALSE, 'findings' => []],
        ];
        return $simulation;
      });
    $editor->expects($this->never())->method('applyCommands');

    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('dungeon_command_plan_rejected:placement_overlap');
    (new DungeonCommandPlanApplier($editor))->applyPlan($plan);
  }

}
