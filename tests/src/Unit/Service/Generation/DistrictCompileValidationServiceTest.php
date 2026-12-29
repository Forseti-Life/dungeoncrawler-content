<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Focused compile validation receipt tests for DG-024.
 *
 * @group dungeoncrawler_content
 */
#[Group('dungeoncrawler_content')]
final class DistrictCompileValidationServiceTest extends UnitTestCase {

  private const PLACEMENT_ID = '11111111-1111-4111-8111-111111111111';
  private const VERSION_ID = '22222222-2222-4222-8222-222222222222';

  public function testValidDistrictProducesReadOnlyReceipt(): void {
    $service = new DistrictCompileValidationService();
    $receipt = $service->validate($this->validDungeon(), $this->validRooms());

    $this->assertTrue($receipt['valid']);
    $this->assertSame([], $receipt['blockers']);
    $this->assertSame(DistrictCompileValidationService::SCHEMA_VERSION, $receipt['schema_version']);
    $this->assertSame(DistrictCompileValidationService::BASIS, $receipt['basis']);
    $this->assertSame('district-validate-one', $receipt['district_id']);
    foreach (DistrictCompileValidationService::CATEGORIES as $category) {
      $this->assertTrue($receipt['checks'][$category]['passed'], $category);
      $this->assertSame(0, $receipt['checks'][$category]['blocker_count'], $category);
    }
    $this->assertSame(0, $receipt['counts']['blockers']);
    $this->assertSame(2401, $receipt['surface']['hex_count']);
    $this->assertSame(1, $receipt['surface']['group_count']);
    $this->assertSame(1, $receipt['surface']['entry_port_count']);
    $this->assertSame(self::PLACEMENT_ID, $receipt['surface']['entrance_group_id']);
    $this->assertSame(1, $receipt['surface']['r10_parent_count']);
    $this->assertFalse($receipt['editor_validation']['called']);
    $this->assertFalse($receipt['evidence']['published']);
    $this->assertFalse($receipt['evidence']['draft_mutated']);
    $this->assertFalse($receipt['evidence']['canonical_written']);
    $this->assertFalse($receipt['evidence']['h3_table_written']);
    $this->assertTrue($receipt['evidence']['validated_before_publish']);
    $this->assertTrue($receipt['evidence']['compile_attempted']);
    $this->assertFalse($receipt['evidence']['simulation_only']);
  }

  public function testInvalidEdgeAndUnownedPortProducePortBlockers(): void {
    $service = new DistrictCompileValidationService();

    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['entry_ports'][0]['edge'] = 'bad';
    $receipt = $service->validate($this->validDungeon(), $rooms);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['ports']['passed']);
    $this->assertContains('district_compile_port_invalid', array_column($receipt['blockers'], 'code'));

    $dungeon = $this->validDungeon();
    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['entry_ports'][] = [
      'port_id' => 'orphan',
      'hex' => ['q' => 5, 'r' => 5],
      'edge' => 0,
      'is_default' => FALSE,
    ];
    $receipt = $service->validate($dungeon, $rooms);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['ports']['passed']);
    $port_codes = array_values(array_filter($receipt['blockers'], static fn(array $b): bool => $b['category'] === 'ports'));
    $this->assertContains('district_compile_port_unowned', array_column($port_codes, 'code'));

    $dungeon = $this->validDungeon();
    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['entry_ports'][0]['edge'] = 99;
    $receipt = $service->validate($dungeon, $rooms);
    $this->assertFalse($receipt['checks']['ports']['passed']);
    $this->assertContains('district_compile_port_invalid', array_column($receipt['blockers'], 'code'));
  }

  public function testInvalidElevationInputsAndOverridesProduceElevationBlockers(): void {
    $service = new DistrictCompileValidationService();
    $receipt = $service->validate($this->validDungeon(), $this->validRooms(), [
      'r14_elevations' => ['0:0' => 'not-a-number'],
      'base_overrides' => ['0:0' => ['elevation_ft' => 1.5]],
      'placed_overrides' => ['1:0' => ['elevation_ft' => '15']],
    ]);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['elevation']['passed']);
    $this->assertContains('district_compile_elevation_invalid', array_column($receipt['blockers'], 'code'));

    $receipt = $service->validate($this->validDungeon(), $this->validRooms(), [
      'placed_overrides' => ['1:0' => ['elevation_ft' => 5]],
    ]);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['elevation']['passed']);
    $this->assertContains('district_compile_elevation_mismatch', array_column($receipt['blockers'], 'code'));
  }

  public function testBoundaryElevationOnlyConstrainsPassableEdgesAndAllowsCliffs(): void {
    $service = new DistrictCompileValidationService();
    $candidate_h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $external_h3 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($candidate_h3, 1),
      static fn(string $neighbor): bool => $neighbor !== $candidate_h3,
    ))[0];
    $surface = ['hexes' => [[
      'h3_index_res14' => $candidate_h3,
      'q' => 0,
      'r' => 0,
      'terrain_type' => 'grass',
      'passable' => TRUE,
      'elevation_ft' => -20,
    ]]];
    $check = new \ReflectionMethod($service, 'checkBoundaryElevations');
    $options = [
      'neighbor_r14_elevations' => [$external_h3 => -10],
      'neighbor_r14_passable' => [$external_h3 => TRUE],
      'neighbor_r14_locked' => [$external_h3 => FALSE],
    ];
    $blockers = [];
    $check->invokeArgs($service, [$surface, $options, &$blockers, TRUE]);
    $this->assertNotContains(
      'district_compile_boundary_elevation_discontinuity',
      array_column($blockers, 'code'),
    );

    $options['neighbor_r14_elevations'][$external_h3] = -5;
    $blockers = [];
    $check->invokeArgs($service, [$surface, $options, &$blockers, TRUE]);
    $this->assertContains(
      'district_compile_boundary_elevation_discontinuity',
      array_column($blockers, 'code'),
    );

    $options['neighbor_r14_elevations'][$external_h3] = 20;
    $options['neighbor_r14_passable'][$external_h3] = FALSE;
    $blockers = [];
    $check->invokeArgs($service, [$surface, $options, &$blockers, TRUE]);
    $this->assertNotContains(
      'district_compile_boundary_elevation_discontinuity',
      array_column($blockers, 'code'),
    );

    $receipt = $service->validate($this->validDungeon(), $this->validRooms(), [
      'r14_elevations' => ['0:0' => 0.0],
    ]);
    $this->assertTrue($receipt['valid']);
  }

  public function testMissingRoomDuplicatePlacementAndInvalidOriginProduceRoomAndOwnershipBlockers(): void {
    $service = new DistrictCompileValidationService();

    $receipt = $service->validate($this->validDungeon(), []);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['rooms']['passed']);
    $this->assertContains('district_compile_room_missing', array_column($receipt['blockers'], 'code'));

    $dungeon = $this->validDungeon();
    $dungeon['room_placements'][] = $dungeon['room_placements'][0];
    $receipt = $service->validate($dungeon, $this->validRooms());
    $this->assertFalse($receipt['checks']['rooms']['passed']);
    $this->assertContains('district_compile_placement_duplicate', array_column($receipt['blockers'], 'code'));

    $dungeon = $this->validDungeon();
    unset($dungeon['metadata']['h3_origin']);
    $receipt = $service->validate($dungeon, $this->validRooms());
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['r10_r14_ownership']['passed']);
    $this->assertContains('district_compile_h3_origin_missing', array_column($receipt['blockers'], 'code'));

    $dungeon = $this->validDungeon();
    $dungeon['metadata']['h3_origin']['latitude'] = 'bad';
    $receipt = $service->validate($dungeon, $this->validRooms());
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['r10_r14_ownership']['passed']);
    $this->assertContains('district_compile_h3_origin_invalid', array_column($receipt['blockers'], 'code'));
  }

  public function testVerticalTransitionProfileAndPathValidation(): void {
    $service = new DistrictCompileValidationService();

    $dungeon = $this->validDungeon();
    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['hexes'] = $this->stairHexes(5);
    $receipt = $service->validate($dungeon, $rooms);
    $this->assertTrue($receipt['valid']);
    $this->assertTrue($receipt['checks']['vertical_transitions']['passed']);

    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['hexes'] = $this->stairHexes(3);
    $receipt = $service->validate($dungeon, $rooms);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['vertical_transitions']['passed']);
    $this->assertContains('district_compile_vertical_transition_invalid', array_column($receipt['blockers'], 'code'));

    $rooms = $this->validRooms();
    $rooms[self::PLACEMENT_ID]['hexes'] = $this->stairHexes(5);
    $rooms[self::PLACEMENT_ID]['hexes'][2]['elevation_ft'] = 15;
    $receipt = $service->validate($dungeon, $rooms);
    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['vertical_transitions']['passed']);
    $this->assertContains('district_compile_vertical_transition_invalid', array_column($receipt['blockers'], 'code'));
  }

  public function testEditorValidationFindingsAreMappedWithoutWrites(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('validateAggregate')
      ->with(['dungeon' => $this->validDungeon()], 'publication', 'publication')
      ->willReturn([
        'schema_version' => 'dungeon-editor-validation-result-v1',
        'profile' => 'publication',
        'draft_id' => NULL,
        'revision' => NULL,
        'is_valid' => FALSE,
        'findings' => [
          [
            'severity' => 'error',
            'code' => 'district_r10_parent_mismatch',
            'message' => 'District spans two R10 parents.',
            'subjects' => ['district-validate-one'],
          ],
          [
            'severity' => 'error',
            'code' => 'district_level_transition_elevation_invalid',
            'message' => 'Stair path elevation mismatch.',
            'subjects' => ['district-validate-one'],
          ],
        ],
        'counts' => ['error' => 2, 'warning' => 0, 'info' => 0],
        'validated_at' => '2026-01-01T00:00:00+00:00',
      ]);
    foreach (['applyCommands', 'applyCommand', 'publish', 'validateAndStoreDraft', 'publicationReadiness', 'simulateCommands'] as $forbidden) {
      $editor->expects($this->never())->method($forbidden);
    }

    $service = new DistrictCompileValidationService($editor);
    $receipt = $service->validate($this->validDungeon(), $this->validRooms());

    $this->assertFalse($receipt['valid']);
    $this->assertTrue($receipt['editor_validation']['called']);
    $this->assertFalse($receipt['editor_validation']['is_valid']);
    $this->assertSame(2, $receipt['editor_validation']['finding_count']);
    $this->assertFalse($receipt['checks']['r10_r14_ownership']['passed']);
    $this->assertFalse($receipt['checks']['vertical_transitions']['passed']);
    $this->assertSame(
      ['district_r10_parent_mismatch', 'district_level_transition_elevation_invalid'],
      array_values(array_unique(array_column($receipt['blockers'], 'code'))),
    );
    $this->assertFalse($receipt['evidence']['published']);
    $this->assertFalse($receipt['evidence']['draft_mutated']);
  }

  public function testPlanSimulationValidatesProjectedDungeonWithoutApplying(): void {
    $draft_id = '11111111-1111-4111-8111-111111111111';
    $plan = [
      'schema_version' => 'editor-generation-plan-v1',
      'generation_type' => 'dungeon_layout',
      'seed' => 42,
      'metadata' => ['generated_by' => 'test'],
      'validation' => ['is_valid' => TRUE, 'findings' => []],
      'command_plan' => [
        'schema_version' => 'editor-gm-command-plan-v1',
        'draft_id' => $draft_id,
        'base_revision' => 3,
        'seed' => 42,
        'steps' => [
          [
            'command_type' => 'place_room',
            'payload' => [
              'placement_id' => self::PLACEMENT_ID,
              'room_id' => 'hall',
              'version_id' => self::VERSION_ID,
              'origin' => ['q' => 0, 'r' => 0],
              'rotation_steps' => 0,
              'label' => 'Hall',
            ],
          ],
        ],
      ],
    ];

    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->willReturnCallback(static function (string $received_draft_id, array $commands, string $profile): array {
        return [
          'schema_version' => 'dungeon-editor-simulation-v1',
          'draft_id' => $received_draft_id,
          'base_revision' => 3,
          'projected_revision' => 4,
          'applied' => [
            [
              'command_id' => $commands[0]['command_id'],
              'type' => 'place_room',
              'result_revision' => 4,
              'placement_id' => self::PLACEMENT_ID,
            ],
          ],
          'rejected' => NULL,
          'dungeon' => [],
          'validation' => ['is_valid' => TRUE, 'findings' => []],
          'profile' => $profile,
        ];
      });
    foreach (['applyCommands', 'applyCommand', 'publish', 'validateAndStoreDraft', 'publicationReadiness', 'validateAggregate'] as $forbidden) {
      $editor->expects($this->never())->method($forbidden);
    }

    $service = new DistrictCompileValidationService($editor);
    $receipt = $service->validatePlan($plan, $this->validRooms(), [
      'dungeon' => $this->validDungeon(),
      'skip_editor_validation' => TRUE,
    ]);

    $this->assertTrue($receipt['valid']);
    $this->assertSame('simulation', $receipt['plan']['mode']);
    $this->assertSame(0, $receipt['plan']['applied_count']);
    $this->assertSame(1, $receipt['plan']['simulated_count']);
    $this->assertSame([self::PLACEMENT_ID], $receipt['plan']['placement_ids']);
    $this->assertTrue($receipt['plan']['plan_validated']);
    $this->assertTrue($receipt['plan']['expected_revisions_respected']);
    $this->assertTrue($receipt['plan']['simulation_preflight_passed']);
    $this->assertFalse($receipt['plan']['draft_mutated']);
    $this->assertFalse($receipt['plan']['published']);
    $this->assertTrue($receipt['evidence']['simulation_only']);
    $this->assertFalse($receipt['evidence']['draft_mutated']);
    $this->assertFalse($receipt['evidence']['published']);
    $this->assertFalse($receipt['evidence']['canonical_written']);
    $this->assertFalse($receipt['evidence']['h3_table_written']);
  }

  public function testRejectedPlanSimulationProducesInvalidReceiptWithoutWrites(): void {
    $draft_id = '11111111-1111-4111-8111-111111111111';
    $plan = [
      'schema_version' => 'editor-generation-plan-v1',
      'seed' => 42,
      'command_plan' => [
        'schema_version' => 'editor-gm-command-plan-v1',
        'draft_id' => $draft_id,
        'base_revision' => 3,
        'seed' => 42,
        'steps' => [
          [
            'command_type' => 'place_room',
            'payload' => [
              'room_id' => 'hall',
              'version_id' => self::VERSION_ID,
              'origin' => ['q' => 0, 'r' => 0],
              'rotation_steps' => 0,
              'label' => 'Hall',
            ],
          ],
        ],
      ],
    ];
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('simulateCommands')
      ->willReturn([
        'schema_version' => 'dungeon-editor-simulation-v1',
        'draft_id' => $draft_id,
        'base_revision' => 3,
        'projected_revision' => 4,
        'applied' => [],
        'rejected' => ['code' => 'placement_conflict'],
        'dungeon' => [],
        'validation' => ['is_valid' => FALSE, 'findings' => []],
      ]);
    foreach (['applyCommands', 'applyCommand', 'publish', 'validateAndStoreDraft', 'publicationReadiness', 'validateAggregate'] as $forbidden) {
      $editor->expects($this->never())->method($forbidden);
    }

    $service = new DistrictCompileValidationService($editor);
    $receipt = $service->validatePlan($plan, $this->validRooms(), ['dungeon' => $this->validDungeon()]);

    $this->assertFalse($receipt['valid']);
    $this->assertFalse($receipt['checks']['rooms']['passed']);
    $this->assertContains('district_compile_plan_invalid', array_column($receipt['blockers'], 'code'));
    $this->assertTrue($receipt['evidence']['simulation_only']);
    $this->assertFalse($receipt['evidence']['draft_mutated']);
    $this->assertFalse($receipt['evidence']['published']);
  }

  public function testServiceSourceContainsNoWriteOrApplyOperations(): void {
    $source = file_get_contents(dirname(__DIR__, 5) . '/src/Service/Generation/DistrictCompileValidationService.php');
    $this->assertIsString($source);
    foreach ([
      '->insert(',
      '->update(',
      '->delete(',
      '->publish(',
      'applyPlan',
      'applyCommands',
      'applyCommand',
      'storePublishedPackage',
      'publicationReadiness',
      'validateAndStoreDraft',
      '$this->database',
    ] as $forbidden) {
      $this->assertStringNotContainsString($forbidden, $source);
    }
  }

  private function validDungeon(): array {
    return [
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_id' => 'district-validate-one',
      'name' => 'Validation District',
      'description' => 'Focused compile validation fixture.',
      'depth' => 0,
      'theme' => 'city',
      'kind' => 'district',
      'hex_grid' => [
        'orientation' => 'flat-top',
        'hex_size_ft' => 5,
        'origin' => ['q' => 0, 'r' => 0],
        'coordinate_system' => 'axial',
      ],
      'room_placements' => [
        [
          'placement_id' => self::PLACEMENT_ID,
          'room_id' => 'hall',
          'version_id' => self::VERSION_ID,
          'origin' => ['q' => 0, 'r' => 0],
          'rotation_steps' => 0,
          'label' => 'Hall',
          'is_level_entrance' => TRUE,
          'tags' => [],
        ],
      ],
      'port_links' => [],
      'regions' => [],
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'catalog_version' => str_repeat('a', 64),
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
      ],
    ];
  }

  private function validRooms(): array {
    return [
      self::PLACEMENT_ID => [
        'room_id' => 'hall',
        'name' => 'Hall',
        'room_type' => 'dungeon',
        'size_category' => 'medium',
        'hexes' => [
          ['q' => 0, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0],
          ['q' => 1, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0],
          ['q' => 0, 'r' => 1, 'terrain_type' => 'grass', 'elevation_ft' => 0],
        ],
        'entry_ports' => [
          ['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE],
        ],
        'terrain' => ['type' => 'grass'],
        'lighting' => ['level' => 'bright_light', 'light_sources' => []],
        'metadata' => ['tags' => []],
      ],
    ];
  }

  private function stairHexes(int $count): array {
    $elevations = [0, -5, -10, -15, -20];
    $hexes = [];
    for ($i = 0; $i < $count; $i++) {
      $hexes[] = [
        'q' => $i,
        'r' => 0,
        'terrain_type' => 'stairs',
        'elevation_ft' => $elevations[$i],
      ];
    }
    return $hexes;
  }

}
