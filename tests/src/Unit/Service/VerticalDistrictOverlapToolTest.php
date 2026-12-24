<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\InspectVerticalDistrictOverlapTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\SyncVerticalDistrictTransitionsTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests vertical district overlap inspection and confirmed transition sync.
 *
 */
#[Group('dungeoncrawler_content')]
final class VerticalDistrictOverlapToolTest extends UnitTestCase {

  public function testInspectReportsOverlapPreviewProfilesAndReciprocalConnectors(): void {
    $fixture = $this->fixture();
    $result = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $this->assertSame('vertical-district-overlap-v1', $result['schema_version']);
    $this->assertSame('Forseti', $result['world_id']);
    $this->assertSame($fixture['parent'], $result['district_cell_r10']);
    $this->assertSame(3, $result['current_revision']);
    $this->assertSame(3, $result['other_revision']);
    $this->assertSame(5, $result['overlap_cell_count']);
    $this->assertSame(5, $result['clear_overlap_cell_count']);
    $this->assertSame(0, $result['blocked_overlap_cell_count']);
    $this->assertSame([], $result['blockers']);
    $this->assertFalse($result['blockers_truncated']);
    $this->assertSame($fixture['current_h3_cells'], $result['overlap_h3_cells']);
    $this->assertSame($fixture['current_h3_cells'], $result['clear_overlap_h3_cells']);
    $this->assertSame($fixture['current_h3_cells'], $result['recommended_path']);
    $this->assertNotEmpty($result['candidate_paths']);

    $selected = $result['selected_path'];
    $this->assertSame($fixture['current_h3_cells'], $selected['h3_cells']);
    $this->assertSame($fixture['other_h3_cells'], $selected['other_h3_cells']);
    $this->assertFalse($selected['explicit']);
    $this->assertSame(0, $selected['upper_level_id']);
    $this->assertSame(-1, $selected['lower_level_id']);
    $this->assertSame(5, $selected['step_elevation_ft']);
    $this->assertSame($this->profile($fixture['current_local_hexes'], 0), $selected['upper_profile']);
    $this->assertSame($this->profile($fixture['other_local_hexes'], 20), $selected['lower_profile']);

    $this->assertSame('current', $result['upper_role']);
    $this->assertSame('current-draft', $result['current']['draft_id']);
    $this->assertSame('current-district', $result['current']['dungeon_id']);
    $this->assertSame(0, $result['current']['level_id']);
    $this->assertSame('room', $result['current']['ground_mode']);
    $this->assertSame('current-ground', $result['current']['ground_placement_id']);
    $this->assertSame($fixture['anchor'], $result['current']['anchor_h3_r14']);
    $this->assertSame('target_connect_second', $result['other']['role']);
    $this->assertSame(-1, $result['other']['level_id']);
    $this->assertSame([], $result['current']['transition_h3_cells']);
    $this->assertSame([], $result['other']['transition_h3_cells']);

    $this->assertTrue($result['connector_publishable']);
    $this->assertSame([], $result['connector_errors']);
    $this->assertSame($fixture['expected_connector_ids'], $result['connector_ids']);
    $this->assertCount(2, $result['connector_previews']);
    $first = $result['connector_previews'][0];
    $second = $result['connector_previews'][1];
    $this->assertSame($fixture['expected_connector_ids'][0], $first['connection_id']);
    $this->assertSame(0, $first['from_level_id']);
    $this->assertSame(-1, $first['to_level_id']);
    $this->assertSame($fixture['current_h3_cells'][2], $first['from_h3_index_res14']);
    $this->assertSame($fixture['other_h3_cells'][2], $first['to_h3_index_res14']);
    $this->assertSame('current-room', $first['from_room_id']);
    $this->assertSame('other-room', $first['to_room_id']);
    $this->assertSame('stairs', $first['kind']);
    $this->assertSame('one_way', $first['direction']);
    $this->assertSame('open', $first['default_state']);
    $this->assertSame(1, $first['is_discovered_default']);
    $this->assertSame($fixture['expected_connector_ids'][1], $second['connection_id']);
    $this->assertSame(-1, $second['from_level_id']);
    $this->assertSame(0, $second['to_level_id']);
    $this->assertSame($fixture['other_h3_cells'][2], $second['from_h3_index_res14']);
    $this->assertSame($fixture['current_h3_cells'][2], $second['to_h3_index_res14']);

    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['preview_hash']);
    $this->assertSame([
      'steps' => [
        'Shape the primary district ground first; the target district ground must overlap the same clear hexes.',
        'Review the overlapping clear hexes, selected five-cell path, and reciprocal one-way stair preview with the author.',
        'Only after explicit author confirmation, call sync_vertical_district_transitions with both revisions, the preview_hash, and confirmed=true.',
      ],
      'requires_confirmation' => TRUE,
    ], $result['workflow']);
    $this->assertSame(
      'Present the overlap, selected five-cell path, and reciprocal one-way stair preview to the author; call sync_vertical_district_transitions only after explicit confirmation.',
      $result['next_step']
    );

    $again = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $this->assertSame($result['preview_hash'], $again['preview_hash']);
  }

  public function testInspectHandlesReversedOrientationAndAutoDetectedGround(): void {
    $fixture = $this->fixture([
      'current_level' => -1,
      'other_level' => 0,
      'explicit_ground' => FALSE,
    ]);
    $result = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $this->assertSame('other', $result['upper_role']);
    $this->assertSame('target_connect_second', $result['other']['role']);
    $this->assertSame('other-draft', $result['other']['draft_id']);
    $this->assertSame(0, $result['other']['level_id']);
    $this->assertSame('primary_shape_first', $result['current']['role']);
    $this->assertSame('current-draft', $result['current']['draft_id']);
    $this->assertSame(-1, $result['current']['level_id']);
    $this->assertSame('room', $result['current']['ground_mode']);
    $this->assertSame('room', $result['other']['ground_mode']);
    $this->assertSame($this->profile($fixture['other_local_hexes'], 0), $result['selected_path']['upper_profile']);
    $this->assertSame($this->profile($fixture['current_local_hexes'], 20), $result['selected_path']['lower_profile']);
    $this->assertSame($fixture['expected_connector_ids'], $result['connector_ids']);
    $first = $result['connector_previews'][0];
    $this->assertSame(0, $first['from_level_id']);
    $this->assertSame(-1, $first['to_level_id']);
    $this->assertSame($fixture['other_h3_cells'][2], $first['from_h3_index_res14']);
    $this->assertSame($fixture['current_h3_cells'][2], $first['to_h3_index_res14']);
  }

  public function testInspectReportsBlockedOverlapAndNoPathWorkflow(): void {
    $fixture = $this->fixture([
      'base_side' => 'other',
      'blocked_side' => 'other',
      'blocked_indices' => [2],
    ]);
    $result = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $this->assertSame(5, $result['overlap_cell_count']);
    $this->assertSame(4, $result['clear_overlap_cell_count']);
    $this->assertSame(1, $result['blocked_overlap_cell_count']);
    $this->assertCount(1, $result['blockers']);
    $this->assertSame($fixture['other_h3_cells'][2], $result['blockers'][0]['h3_index_r14']);
    $this->assertSame('other:blocked_terrain:wall', $result['blockers'][0]['reason']);
    $this->assertNotContains($fixture['other_h3_cells'][2], $result['clear_overlap_h3_cells']);
    $this->assertSame([], $result['candidate_paths']);
    $this->assertNull($result['recommended_path']);
    $this->assertNull($result['selected_path']);
    $this->assertNull($result['preview_hash']);
    $this->assertFalse($result['connector_publishable']);
    $this->assertSame([], $result['connector_ids']);
    $this->assertSame([], $result['connector_previews']);
    $this->assertSame('base', $result['other']['ground_mode']);
    $this->assertSame('', $result['other']['ground_placement_id']);
    $this->assertSame([
      'steps' => [
        'Shape the primary district ground where the vertical transition will land.',
        'Make sure the target district has at least five overlapping clear hexes along a contiguous path.',
        'Call inspect_vertical_district_overlap again to preview the path and preview_hash.',
      ],
      'requires_confirmation' => TRUE,
    ], $result['workflow']);
    $this->assertSame(
      'Shape the primary district ground until at least one clear five-cell overlapping path exists in both vertically stacked districts.',
      $result['next_step']
    );
  }

  public function testInspectRejectsSameDraftAndMismatchedDistrictIdentities(): void {
    $fixture = $this->fixture();
    $args = $fixture['inspect_arguments'];
    $args['other_district_draft_id'] = 'current-draft';
    $this->assertFailure(\InvalidArgumentException::class, 'vertical_overlap_district_drafts_required', static function () use ($fixture, $args): void {
      $fixture['inspect_tool']->execute($args, $fixture['context']);
    });

    $world = $this->fixture(['world_other' => 'OtherWorld']);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_world_mismatch', static function () use ($world): void {
      $world['inspect_tool']->execute($world['inspect_arguments'], $world['context']);
    });

    $kind = $this->fixture(['kind_other' => 'dungeon']);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_district_identity_invalid', static function () use ($kind): void {
      $kind['inspect_tool']->execute($kind['inspect_arguments'], $kind['context']);
    });

    $level = $this->fixture(['other_level' => 2]);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_levels_not_adjacent', static function () use ($level): void {
      $level['inspect_tool']->execute($level['inspect_arguments'], $level['context']);
    });
  }

  public function testInspectRejectsMissingIdentityAndOriginMetadata(): void {
    $level = $this->fixture(['omit_level_current' => TRUE]);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_level_id_missing', static function () use ($level): void {
      $level['inspect_tool']->execute($level['inspect_arguments'], $level['context']);
    });

    $origin = $this->fixture(['omit_origin_other' => TRUE]);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_district_origin_missing', static function () use ($origin): void {
      $origin['inspect_tool']->execute($origin['inspect_arguments'], $origin['context']);
    });

    $mismatch = $this->fixture(['origin_other_cell' => 'second_parent']);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_district_cell_mismatch', static function () use ($mismatch): void {
      $mismatch['inspect_tool']->execute($mismatch['inspect_arguments'], $mismatch['context']);
    });
  }

  public function testInspectRejectsInvalidUnresolvedAndAmbiguousGround(): void {
    $invalid = $this->fixture();
    $args = ['current_ground_placement_id' => 12] + $invalid['inspect_arguments'];
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_placement_invalid', static function () use ($invalid, $args): void {
      $invalid['inspect_tool']->execute($args, $invalid['context']);
    });

    $unresolved = $this->fixture(['current_resolved' => FALSE]);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_unresolved:current-ground', static function () use ($unresolved): void {
      $unresolved['inspect_tool']->execute($unresolved['inspect_arguments'], $unresolved['context']);
    });

    $missing = $this->fixture();
    $args = ['other_ground_placement_id' => 'missing-ground'] + $missing['inspect_arguments'];
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_unresolved:missing-ground', static function () use ($missing, $args): void {
      $missing['inspect_tool']->execute($args, $missing['context']);
    });

    $ambiguous = $this->fixture([
      'explicit_ground' => FALSE,
      'extra_street_current' => TRUE,
    ]);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_ambiguous', static function () use ($ambiguous): void {
      $ambiguous['inspect_tool']->execute($ambiguous['inspect_arguments'], $ambiguous['context']);
    });

    $invalid_anchor = $this->fixture(['anchor_current' => 'bad-anchor']);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_anchor_invalid:current-ground', static function () use ($invalid_anchor): void {
      $invalid_anchor['inspect_tool']->execute($invalid_anchor['inspect_arguments'], $invalid_anchor['context']);
    });

    $anchor_mismatch = $this->fixture(['anchor_current' => 'second_anchor']);
    $this->assertFailure(\DomainException::class, 'vertical_overlap_ground_district_cell_mismatch:current-ground', static function () use ($anchor_mismatch): void {
      $anchor_mismatch['inspect_tool']->execute($anchor_mismatch['inspect_arguments'], $anchor_mismatch['context']);
    });
  }

  public function testInspectValidatesExplicitPathArguments(): void {
    $fixture = $this->fixture();
    $cells = $fixture['current_h3_cells'];

    $this->assertInspectPathFailure($fixture, ['h3_cells' => array_slice($cells, 0, 4)], 'vertical_district_path_must_have_five_h3_cells:current');
    $this->assertInspectPathFailure($fixture, ['h3_cells' => [123, $cells[1], $cells[2], $cells[3], $cells[4]]], 'vertical_district_h3_cell_invalid:current:0');
    $this->assertInspectPathFailure($fixture, ['h3_cells' => ['not-an-h3-cell', $cells[1], $cells[2], $cells[3], $cells[4]]], 'vertical_district_h3_cell_invalid:current:0');
    $this->assertInspectPathFailure($fixture, ['h3_cells' => [$cells[0], $cells[0], $cells[1], $cells[2], $cells[3]]], 'vertical_district_path_duplicate_h3_cell:current');
    $this->assertInspectPathFailure($fixture, ['h3_cells' => [$fixture['second_anchor'], $cells[1], $cells[2], $cells[3], $cells[4]]], 'vertical_district_path_cell_outside_district:current');
    $this->assertInspectPathFailure($fixture, ['h3_cells' => [$cells[0], $cells[2], $cells[1], $cells[3], $cells[4]]], 'vertical_district_path_must_be_contiguous:current');

    $outside = [];
    for ($q = 5; $q < 10; $q++) {
      $outside[] = H3SpatialHelper::h3CellAtOffset($fixture['anchor'], $q, 0);
    }
    $this->assertInspectPathFailure($fixture, ['h3_cells' => array_merge($cells, [$outside[0]]) === [] ? [] : [$cells[3], $cells[4], $outside[0], $outside[1], $outside[2]]], 'vertical_district_path_cell_missing:current:' . $outside[0]);

    $not_overlap = $this->fixture(['other_q_start' => 5]);
    $this->assertInspectPathFailure($not_overlap, ['h3_cells' => $cells], 'vertical_district_path_cell_not_in_overlap:current:' . $cells[0]);

    $blocked_own = $this->fixture(['base_side' => 'current', 'blocked_side' => 'current', 'blocked_indices' => [2]]);
    $this->assertInspectPathFailure($blocked_own, ['h3_cells' => $blocked_own['current_h3_cells']], 'vertical_district_path_not_clear:current:' . $blocked_own['current_h3_cells'][2] . ':blocked_terrain:wall');

    $blocked_other = $this->fixture(['base_side' => 'other', 'blocked_side' => 'other', 'blocked_indices' => [0]]);
    $this->assertInspectPathFailure($blocked_other, ['h3_cells' => $blocked_other['current_h3_cells']], 'vertical_district_path_not_clear:other:' . $blocked_other['current_h3_cells'][0] . ':blocked_terrain:wall');

    $explicit = $this->fixture();
    $result = $explicit['inspect_tool']->execute([
      'h3_cells' => $cells,
    ] + $explicit['inspect_arguments'], $explicit['context']);
    $this->assertTrue($result['selected_path']['explicit']);
    $this->assertSame($cells, $result['selected_path']['h3_cells']);
  }

  public function testInspectReportsConnectorEndpointBlockers(): void {
    $fixture = $this->fixture();
    $fixture['connectors']->method('assertInterDistrictH3Adjacency')
      ->willThrowException(new \DomainException('connector_endpoint_ineligible'));
    $result = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $this->assertFalse($result['connector_publishable']);
    $this->assertSame(['connector_endpoint_ineligible', 'connector_endpoint_ineligible'], $result['connector_errors']);
    $this->assertCount(2, $result['connector_previews']);
    $this->assertSame($fixture['expected_connector_ids'], $result['connector_ids']);
    $this->assertSame(
      'Resolve connector endpoint blockers before requesting confirmation: connector_endpoint_ineligible; connector_endpoint_ineligible',
      $result['next_step']
    );
  }

  public function testSyncRequiresExplicitConfirmationHashAndRevisions(): void {
    $fixture = $this->fixture();
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $base_args = $fixture['inspect_arguments'] + [
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ];

    $this->assertSyncFailure($fixture, ['confirmed' => FALSE] + $base_args, \DomainException::class, 'vertical_sync_confirmation_required');
    $this->assertSyncFailure($fixture, $base_args, \DomainException::class, 'vertical_sync_confirmation_required');

    $no_hash = $base_args;
    unset($no_hash['preview_hash']);
    $this->assertSyncFailure($fixture, ['confirmed' => TRUE] + $no_hash, \DomainException::class, 'vertical_sync_preview_hash_required');

    $no_revision = ['confirmed' => TRUE] + $base_args;
    unset($no_revision['current_revision']);
    $this->assertSyncFailure($fixture, $no_revision, \DomainException::class, 'vertical_sync_revision_required');

    $this->assertSyncFailure($fixture, ['confirmed' => TRUE, 'current_revision' => '3'] + $base_args, \DomainException::class, 'vertical_sync_revision_stale');
    $this->assertSyncFailure($fixture, ['confirmed' => TRUE, 'current_revision' => 4] + $base_args, \DomainException::class, 'vertical_sync_revision_stale');
    $this->assertSyncFailure($fixture, ['confirmed' => TRUE, 'other_revision' => 9] + $base_args, \DomainException::class, 'vertical_sync_revision_stale');
    $this->assertSyncFailure($fixture, ['confirmed' => TRUE, 'preview_hash' => str_repeat('a', 64)] + $base_args, \DomainException::class, 'vertical_sync_preview_hash_mismatch');
  }

  public function testSyncRejectsConnectorIneligiblePreviewWithoutWriting(): void {
    $fixture = $this->fixture();
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $fixture['connectors']->method('assertInterDistrictH3Adjacency')
      ->willThrowException(new \DomainException('connector_endpoint_ineligible'));

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $this->assertFailure(
      \DomainException::class,
      'vertical_sync_connector_endpoint_ineligible:connector_endpoint_ineligible; connector_endpoint_ineligible',
      static function () use ($fixture, $args): void {
        $fixture['sync_tool']->execute($args, $fixture['context']);
      }
    );
  }

  public function testSyncRejectsMissingPreviewAndFullHashMismatch(): void {
    $no_path = $this->fixture(['base_side' => 'other', 'blocked_side' => 'other', 'blocked_indices' => [2]]);
    $inspect = $no_path['inspect_tool']->execute($no_path['inspect_arguments'], $no_path['context']);
    $this->assertNull($inspect['preview_hash']);
    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => str_repeat('b', 64),
    ] + $no_path['inspect_arguments'];
    $this->assertSyncFailure($no_path, $args, \DomainException::class, 'vertical_sync_preview_hash_mismatch');
  }

  public function testSyncWritesPairedRoomSlopeSetsAndCanonicalConnectors(): void {
    $fixture = $this->fixture(['apply_count' => 2, 'save_count' => 1]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];

    $fixture['rooms']->expects($this->once())
      ->method('createPairedSlopeSets')
      ->with(
        'current-room',
        $this->profile($fixture['current_local_hexes'], 0),
        'other-room',
        $this->profile($fixture['other_local_hexes'], 20),
        'Paired five-foot stairs between adjacent world levels.'
      )
      ->willReturn([
        'upper' => ['version_id' => 'current-stairs-version'],
        'lower' => ['version_id' => 'other-stairs-version'],
      ]);
    $fixture['connectors']->expects($this->once())
      ->method('saveCanonicalConnectors')
      ->with($this->callback(static function (array $payloads) use ($fixture): bool {
        if (count($payloads) !== 2) {
          return FALSE;
        }
        return $payloads[0]['connection_id'] === $fixture['expected_connector_ids'][0]
          && $payloads[0]['from_level_id'] === 0
          && $payloads[0]['to_level_id'] === -1
          && $payloads[0]['from_h3_index_res14'] === $fixture['current_h3_cells'][2]
          && $payloads[0]['to_h3_index_res14'] === $fixture['other_h3_cells'][2]
          && $payloads[0]['kind'] === 'stairs'
          && $payloads[0]['direction'] === 'one_way'
          && $payloads[1]['connection_id'] === $fixture['expected_connector_ids'][1]
          && $payloads[1]['from_level_id'] === -1
          && $payloads[1]['to_level_id'] === 0
          && $payloads[1]['from_h3_index_res14'] === $fixture['other_h3_cells'][2]
          && $payloads[1]['to_h3_index_res14'] === $fixture['current_h3_cells'][2];
      }))
      ->willReturn(['down', 'up']);

    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertSame($fixture['current_h3_cells'], $result['h3_cells']);
    $this->assertSame($fixture['other_h3_cells'], $result['other_h3_cells']);
    $this->assertSame('current-stairs-version', $result['upper']['version_id']);
    $this->assertSame('other-stairs-version', $result['lower']['version_id']);
    $this->assertSame(1, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame(1, $result['lower']['applied_command_plan']['applied_count']);
    $this->assertSame(['down', 'up'], $result['connector_ids']);
    $this->assertSame('Validate both district drafts and their paired vertical level transition.', $result['next_step']);
    $this->assertSame($inspect['preview_hash'], $result['preview_hash']);

    $commands = $fixture['commands']->getArrayCopy();
    $this->assertCount(2, $commands);
    $this->assertSame('current-draft', $commands[0][0]);
    $this->assertSame('other-draft', $commands[1][0]);
    foreach ($commands as [$draft_id, $command]) {
      $this->assertSame('retarget_room_placement', $command['type']);
      $this->assertSame(3, $command['expected_revision']);
      $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $command['command_id']);
      $this->assertArrayHasKey('issued_at', $command);
    }
    $this->assertSame('current-stairs-version', $commands[0][1]['payload']['version_id']);
    $this->assertSame('other-stairs-version', $commands[1][1]['payload']['version_id']);
  }

  public function testSyncWritesBaseOverridesAndRoomSlopeSetForMixedGround(): void {
    $fixture = $this->fixture([
      'base_side' => 'current',
      'apply_count' => 6,
      'save_count' => 1,
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];

    $fixture['rooms']->expects($this->once())
      ->method('createSlopeSet')
      ->with(
        'other-room',
        $this->profile($fixture['other_local_hexes'], 20),
        'Paired five-foot stairs between adjacent world levels.'
      )
      ->willReturn(['version_id' => 'other-stairs-version']);

    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertSame('', $result['upper']['version_id']);
    $this->assertSame(5, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame('other-stairs-version', $result['lower']['version_id']);
    $this->assertSame(1, $result['lower']['applied_command_plan']['applied_count']);

    $commands = $fixture['commands']->getArrayCopy();
    $this->assertCount(6, $commands);
    foreach (array_slice($commands, 0, 5) as $index => [$draft_id, $command]) {
      $this->assertSame('current-draft', $draft_id);
      $this->assertSame('set_district_hex_properties', $command['type']);
      $this->assertSame('', $command['payload']['placement_id']);
      $hex = $fixture['current_local_hexes'][$index];
      $this->assertSame((int) $hex['q'], $command['payload']['q']);
      $this->assertSame((int) $hex['r'], $command['payload']['r']);
      $this->assertSame('stairs', $command['payload']['changes']['terrain_type']);
      $this->assertSame(-5 * $index, $command['payload']['changes']['elevation_ft']);
    }
    $this->assertSame('other-draft', $commands[5][0]);
    $this->assertSame('retarget_room_placement', $commands[5][1]['type']);
    $this->assertSame('other-stairs-version', $commands[5][1]['payload']['version_id']);
  }

  public function testSyncIsIdempotentWhenProfilesAndConnectorsAlreadyExist(): void {
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'existing_connectors' => TRUE,
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $this->assertCount(2, $inspect['existing_connectors']);
    $this->assertEqualsCanonicalizing($fixture['expected_connector_ids'], $inspect['existing_connector_ids']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_sync_unchanged', $result['state']);
    $this->assertSame('current-version', $result['upper']['version_id']);
    $this->assertSame('other-version', $result['lower']['version_id']);
    $this->assertSame(0, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame(0, $result['lower']['applied_command_plan']['applied_count']);
    $this->assertSame($fixture['expected_connector_ids'], $result['connector_ids']);
    $this->assertSame('No changes required; vertical district transitions are already synchronized.', $result['next_step']);
    $this->assertSame($inspect['preview_hash'], $result['preview_hash']);
    $this->assertCount(0, $fixture['commands']->getArrayCopy());
  }

  public function testSyncPublishesMissingConnectorsWithoutRewritingAuthoredProfiles(): void {
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'save_count' => 1,
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertSame(0, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame(0, $result['lower']['applied_command_plan']['applied_count']);
    $this->assertSame(['down', 'up'], $result['connector_ids']);
    $this->assertCount(0, $fixture['commands']->getArrayCopy());
  }

  public function testSyncReplacesLegacyBidirectionalConnectorWithReciprocalCanonicalConnectors(): void {
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'existing_connectors' => TRUE,
      'delete_count' => 1,
      'save_count' => 1,
      'existing_connector_rows' => static function (array $rows): array {
        $rows[0]['direction'] = 'bidirectional';
        unset($rows[0]['from_hex_q'], $rows[0]['from_hex_r'], $rows[0]['to_hex_q'], $rows[0]['to_hex_r']);
        $rows[0]['from_hex'] = ['q' => 0, 'r' => 0];
        $rows[0]['to_hex'] = ['q' => 0, 'r' => 0];
        return $rows;
      },
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertSame(0, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame(0, $result['lower']['applied_command_plan']['applied_count']);
    $this->assertCount(0, $fixture['commands']->getArrayCopy());
    $this->assertSame([$fixture['expected_connector_ids'][0]], $fixture['deleted_connectors']->getArrayCopy());
  }

  public function testSyncReplacesMismatchedCanonicalRowAndDeletesExtraPairRows(): void {
    $extra_id = 'stair-level-extra000000000000000000000000';
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'existing_connectors' => TRUE,
      'delete_count' => 2,
      'save_count' => 1,
      'existing_connector_rows' => static function (array $rows) use ($extra_id): array {
        $rows[1]['from_room_id'] = 'wrong-room';
        $extra = $rows[0];
        $extra['connection_id'] = $extra_id;
        $rows[] = $extra;
        return $rows;
      },
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertEqualsCanonicalizing(
      [$fixture['expected_connector_ids'][1], $extra_id],
      $fixture['deleted_connectors']->getArrayCopy()
    );
  }

  public function testSyncDeletesExtraPairRowWhenCanonicalPairIsValid(): void {
    $extra_id = 'stair-level-extra000000000000000000000000';
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'existing_connectors' => TRUE,
      'delete_count' => 1,
      'save_count' => 1,
      'existing_connector_rows' => static function (array $rows) use ($extra_id): array {
        $extra = $rows[0];
        $extra['connection_id'] = $extra_id;
        $rows[] = $extra;
        return $rows;
      },
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_transitions_synced', $result['state']);
    $this->assertSame([$extra_id], $fixture['deleted_connectors']->getArrayCopy());
  }

  public function testSyncIgnoresUnrelatedDungeonConnectors(): void {
    $fixture = $this->fixture([
      'already_authored' => TRUE,
      'existing_connectors' => TRUE,
      'existing_connector_rows' => static function (array $rows): array {
        $row = $rows[0];
        $row['connection_id'] = 'hallway-1';
        $row['kind'] = 'hallway';
        $row['to_dungeon_id'] = 'unrelated-district';
        $rows[] = $row;
        return $rows;
      },
    ]);
    $inspect = $fixture['inspect_tool']->execute($fixture['inspect_arguments'], $fixture['context']);
    $this->assertCount(3, $inspect['existing_connectors']);

    $args = [
      'confirmed' => TRUE,
      'current_revision' => $inspect['current_revision'],
      'other_revision' => $inspect['other_revision'],
      'preview_hash' => $inspect['preview_hash'],
    ] + $fixture['inspect_arguments'];
    $result = $fixture['sync_tool']->execute($args, $fixture['context']);

    $this->assertSame('vertical_district_sync_unchanged', $result['state']);
    $this->assertCount(0, $fixture['commands']->getArrayCopy());
  }

  /**
   * Asserts an inspect path validation failure and exact message.
   */
  private function assertInspectPathFailure(array $fixture, array $arguments, string $expected): void {
    $this->assertFailure(\InvalidArgumentException::class, $expected, static function () use ($fixture, $arguments): void {
      $fixture['inspect_tool']->execute($arguments + $fixture['inspect_arguments'], $fixture['context']);
    });
  }

  /**
   * Asserts a sync call fails with the expected exception class and message.
   */
  private function assertSyncFailure(array $fixture, array $arguments, string $class, string $expected): void {
    $this->assertFailure($class, $expected, static function () use ($fixture, $arguments): void {
      $fixture['sync_tool']->execute($arguments, $fixture['context']);
    });
  }

  /**
   * Asserts a callable throws the exact failure class and message.
   */
  private function assertFailure(string $class, string $expected, callable $callable): void {
    try {
      $callable();
      $this->fail(sprintf('Expected %s(%s) was not thrown.', $class, $expected));
    }
    catch (\Throwable $exception) {
      $this->assertInstanceOf($class, $exception);
      $this->assertSame($expected, $exception->getMessage());
    }
  }

  /**
   * Builds a two-district vertical overlap fixture.
   *
   * @return array<string, mixed>
   */
  private function fixture(array $options = []): array {
    $current_level = $options['current_level'] ?? 0;
    $other_level = $options['other_level'] ?? -1;
    $current_world = $options['world_current'] ?? 'Forseti';
    $other_world = $options['world_other'] ?? $current_world;
    $kind_current = $options['kind_current'] ?? 'district';
    $kind_other = $options['kind_other'] ?? 'district';
    $base_side = $options['base_side'] ?? '';
    $blocked_side = $options['blocked_side'] ?? '';
    $blocked_indices = $options['blocked_indices'] ?? [];
    $already_authored = (bool) ($options['already_authored'] ?? FALSE);
    $explicit_ground = array_key_exists('explicit_ground', $options) ? (bool) $options['explicit_ground'] : TRUE;
    $other_q_start = (int) ($options['other_q_start'] ?? 0);
    $apply_count = (int) ($options['apply_count'] ?? 0);
    $save_count = (int) ($options['save_count'] ?? 0);
    $existing_connectors = (bool) ($options['existing_connectors'] ?? FALSE);
    $current_revision = (int) ($options['current_revision'] ?? 3);
    $other_revision = (int) ($options['other_revision'] ?? 3);

    $initial_cell = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($initial_cell, H3SpatialHelper::DISTRICT_RESOLUTION);
    $centre = H3SpatialHelper::h3CellCenter($parent);
    $anchor = H3SpatialHelper::latLngToH3Index($centre['latitude'], $centre['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);

    $second_initial = H3SpatialHelper::latLngToH3Index(65.1, -148.2, H3SpatialHelper::TACTICAL_RESOLUTION);
    $second_parent = H3SpatialHelper::h3CellParent($second_initial, H3SpatialHelper::DISTRICT_RESOLUTION);
    $second_centre = H3SpatialHelper::h3CellCenter($second_parent);
    $second_anchor = H3SpatialHelper::latLngToH3Index($second_centre['latitude'], $second_centre['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);

    $current_h3_cells = [];
    $current_local_hexes = [];
    for ($q = 0; $q < 5; $q++) {
      $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
      $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
      $current_h3_cells[] = $cell;
      $current_local_hexes[] = H3SpatialHelper::h3CellOffset($anchor, $cell);
    }
    $other_h3_cells = [];
    $other_local_hexes = [];
    for ($q = $other_q_start; $q < $other_q_start + 5; $q++) {
      $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
      $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
      $other_h3_cells[] = $cell;
      $other_local_hexes[] = H3SpatialHelper::h3CellOffset($anchor, $cell);
    }

    $upper_is_current = $current_level > $other_level;
    $upper_local_hexes = $upper_is_current ? $current_local_hexes : $other_local_hexes;
    $lower_local_hexes = $upper_is_current ? $other_local_hexes : $current_local_hexes;
    $upper_h3_cells = $upper_is_current ? $current_h3_cells : $other_h3_cells;
    $lower_h3_cells = $upper_is_current ? $other_h3_cells : $current_h3_cells;
    $upper_dungeon = $upper_is_current ? 'current-district' : 'other-district';
    $lower_dungeon = $upper_is_current ? 'other-district' : 'current-district';
    $upper_room = $upper_is_current ? 'current-ground' : 'other-ground';
    $lower_room = $upper_is_current ? 'other-ground' : 'current-ground';
    $upper_level = $upper_is_current ? $current_level : $other_level;
    $lower_level = $upper_is_current ? $other_level : $current_level;
    $connector_ids = [
      $this->connectorId($current_world, $upper_level, $upper_h3_cells[2], $lower_level, $lower_h3_cells[2]),
      $this->connectorId($current_world, $lower_level, $lower_h3_cells[2], $upper_level, $upper_h3_cells[2]),
    ];
    $upper_side = $upper_is_current ? 'current' : 'other';
    $lower_side = $upper_is_current ? 'other' : 'current';
    $upper_room_id = $base_side === $upper_side ? $upper_dungeon : $upper_side . '-room';
    $lower_room_id = $base_side === $lower_side ? $lower_dungeon : $lower_side . '-room';
    $canonical_connector_rows = [
      DistrictTransitionRules::expectedConnector(
        $current_world,
        $upper_dungeon,
        $upper_room_id,
        $upper_level,
        $upper_h3_cells[2],
        $lower_dungeon,
        $lower_room_id,
        $lower_level,
        $lower_h3_cells[2],
        $upper_local_hexes[2],
        $lower_local_hexes[2],
      ),
      DistrictTransitionRules::expectedConnector(
        $current_world,
        $lower_dungeon,
        $lower_room_id,
        $lower_level,
        $lower_h3_cells[2],
        $upper_dungeon,
        $upper_room_id,
        $upper_level,
        $upper_h3_cells[2],
        $lower_local_hexes[2],
        $upper_local_hexes[2],
      ),
    ];

    $current_origin_cell = ($options['origin_current_cell'] ?? '') === 'second_parent' ? $second_parent : $parent;
    $other_origin_cell = ($options['origin_other_cell'] ?? '') === 'second_parent' ? $second_parent : $parent;
    $current_anchor_option = $options['anchor_current'] ?? NULL;
    $other_anchor_option = $options['anchor_other'] ?? NULL;
    $current_room_anchor = match ($current_anchor_option) {
      'second_anchor' => $second_anchor,
      'bad-anchor' => 'bad-anchor',
      default => $anchor,
    };
    $other_room_anchor = match ($other_anchor_option) {
      'second_anchor' => $second_anchor,
      'bad-anchor' => 'bad-anchor',
      default => $anchor,
    };

    $current_draft = $this->draft('current-draft', 'current-district', $current_level, $current_origin_cell, $current_revision, $current_world, $kind_current);
    $other_draft = $this->draft('other-draft', 'other-district', $other_level, $other_origin_cell, $other_revision, $other_world, $kind_other);
    if (!empty($options['omit_level_current'])) {
      unset($current_draft['dungeon']['metadata']['level_id']);
    }
    if (!empty($options['omit_origin_other'])) {
      unset($other_draft['dungeon']['metadata']['h3_origin']);
    }

    $room_payloads = [];
    $placements = ['current' => NULL, 'other' => NULL];
    $side_data = [
      'current' => [
        'level' => $current_level,
        'other_level' => $other_level,
        'local' => $current_local_hexes,
        'anchor' => $current_room_anchor,
        'resolved' => !array_key_exists('current_resolved', $options) || $options['current_resolved'] !== FALSE,
      ],
      'other' => [
        'level' => $other_level,
        'other_level' => $current_level,
        'local' => $other_local_hexes,
        'anchor' => $other_room_anchor,
        'resolved' => !array_key_exists('other_resolved', $options) || $options['other_resolved'] !== FALSE,
      ],
    ];

    foreach (['current', 'other'] as $side) {
      $data = $side_data[$side];
      $local = $data['local'];
      $overrides = [];
      foreach ($local as $index => $hex) {
        $blocked = $blocked_side === $side && in_array($index, $blocked_indices, TRUE);
        if ($already_authored && !$blocked) {
          $terrain = 'stairs';
          $elevation = $this->stairElevation($data['level'], $data['other_level'], $index);
        }
        else {
          $terrain = $blocked ? 'wall' : 'dirt';
          $elevation = 0;
        }
        $overrides[$hex['q'] . ':' . $hex['r']] = [
          'terrain_type' => $terrain,
          'elevation_ft' => $elevation,
        ];
      }
      $draft_key = $side . '_draft';
      if ($base_side === $side) {
        ${$draft_key}['dungeon']['metadata']['district_hex_overrides'] = ['' => $overrides];
        continue;
      }

      $room_id = $side . '-room';
      $version_id = $side . '-version';
      $room = $this->groundRoom($room_id, $data['anchor'], $local);
      $room['room_type'] = 'street';
      if ($already_authored) {
        foreach ($room['hexes'] as $index => &$hex) {
          $hex['terrain_type'] = 'stairs';
          $hex['elevation_ft'] = $this->stairElevation($data['level'], $data['other_level'], $index);
        }
        unset($hex);
      }
      $placement = $this->groundPlacement($side . '-ground', $room_id, $version_id);
      $placement['resolved'] = $data['resolved'];
      if ($base_side === '') {
        // Both room sides are explicit by default; auto detection resolves this below.
      }
      $placements[$side] = $placement;
      $room_payloads[$version_id] = $room;
      ${$draft_key}['dungeon']['room_placements'] = [$placement];
    }

    if (!empty($options['extra_street_current'])) {
      $extra_room_id = 'current-room-2';
      $extra_version_id = 'current-version-2';
      $extra_room = $this->groundRoom($extra_room_id, $current_room_anchor, $current_local_hexes);
      $extra_room['room_type'] = 'street';
      $extra_placement = $this->groundPlacement('current-ground-2', $extra_room_id, $extra_version_id);
      $placements['current'] = [$placements['current'], $extra_placement];
      $room_payloads[$extra_version_id] = $extra_room;
      $current_draft['dungeon']['room_placements'][] = $extra_placement;
    }

    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturnMap([
      ['current-draft', $current_draft],
      ['other-draft', $other_draft],
    ]);
    $current_model = $this->modelForSide('current', $placements['current'], $current_local_hexes, $base_side === 'current', $already_authored, $current_level, $other_level, $blocked_side, $blocked_indices, $current_revision);
    $other_model = $this->modelForSide('other', $placements['other'], $other_local_hexes, $base_side === 'other', $already_authored, $other_level, $current_level, $blocked_side, $blocked_indices, $other_revision);
    $editor->method('describe')->willReturnMap([
      ['current-draft', $current_model],
      ['other-draft', $other_model],
    ]);
    $room_version_map = [];
    foreach ($room_payloads as $version_id => $payload) {
      $room_version_map[] = [$version_id, $payload];
    }
    $editor->method('roomVersion')->willReturnMap($room_version_map);

    $commands = new \ArrayObject();
    $editor->expects($this->exactly($apply_count))
      ->method('applyCommand')
      ->willReturnCallback(static function (string $draft_id, array $command) use ($commands): array {
        $commands[] = [$draft_id, $command];
        return ['result_revision' => 4];
      });

    $stored_connector_rows = $existing_connectors ? $canonical_connector_rows : [];
    if (isset($options['existing_connector_rows']) && is_callable($options['existing_connector_rows'])) {
      $stored_connector_rows = ($options['existing_connector_rows'])($canonical_connector_rows);
    }
    $delete_count = (int) ($options['delete_count'] ?? 0);
    $deleted_connectors = new \ArrayObject();

    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->method('loadCanonicalConnectorsForDungeon')
      ->willReturnCallback(static function (string $dungeon_id) use ($stored_connector_rows): array {
        return array_values(array_filter(
          $stored_connector_rows,
          static fn(array $row): bool => (string) ($row['dungeon_id'] ?? '') === $dungeon_id
            || (string) ($row['to_dungeon_id'] ?? '') === $dungeon_id
        ));
      });
    $connectors->expects($this->exactly($delete_count))
      ->method('deleteCanonicalConnector')
      ->willReturnCallback(static function (string $connection_id) use ($deleted_connectors): void {
        $deleted_connectors[] = $connection_id;
      });
    $connectors->expects($this->exactly($save_count))
      ->method('saveCanonicalConnectors')
      ->willReturn(['down', 'up']);

    $context = new DungeonEditorGmToolContext(
      'current-draft',
      'editing',
      $editor,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('00000003-0000-4000-8000-000000000003');
    $service = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\VerticalDistrictOverlapService($rooms, $connectors, $uuid);

    $inspect_arguments = ['other_district_draft_id' => 'other-draft'];
    if ($explicit_ground) {
      if ($base_side !== 'current') {
        $inspect_arguments['current_ground_placement_id'] = 'current-ground';
      }
      if ($base_side !== 'other') {
        $inspect_arguments['other_ground_placement_id'] = 'other-ground';
      }
    }

    return [
      'inspect_tool' => new InspectVerticalDistrictOverlapTool($service),
      'sync_tool' => new SyncVerticalDistrictTransitionsTool($service),
      'context' => $context,
      'inspect_arguments' => $inspect_arguments,
      'parent' => $parent,
      'anchor' => $anchor,
      'second_anchor' => $second_anchor,
      'current_h3_cells' => $current_h3_cells,
      'other_h3_cells' => $other_h3_cells,
      'current_local_hexes' => $current_local_hexes,
      'other_local_hexes' => $other_local_hexes,
      'expected_connector_ids' => $connector_ids,
      'rooms' => $rooms,
      'connectors' => $connectors,
      'commands' => $commands,
      'deleted_connectors' => $deleted_connectors,
      'canonical_connector_rows' => $canonical_connector_rows,
    ];
  }

  private function modelForSide(
    string $side,
    array|NULL $placement,
    array $local_hexes,
    bool $is_base,
    bool $already_authored,
    int $level,
    int $other_level,
    string $blocked_side,
    array $blocked_indices,
    int $revision
  ): array {
    $base_hexes = [];
    if ($is_base) {
      foreach ($local_hexes as $index => $hex) {
        $blocked = $blocked_side === $side && in_array($index, $blocked_indices, TRUE);
        if ($already_authored && !$blocked) {
          $base_hexes[] = $hex + [
            'terrain_type' => 'stairs',
            'elevation_ft' => $this->stairElevation($level, $other_level, $index),
          ];
        }
        else {
          $base_hexes[] = $hex + [
            'terrain_type' => $blocked ? 'wall' : 'dirt',
            'elevation_ft' => 0,
          ];
        }
      }
    }
    $model = [
      'revision' => $revision,
      'base_hexes' => $base_hexes,
      'placements' => [],
      'occupancy' => [],
    ];
    $placements = $placement === NULL ? [] : (array_is_list($placement) ? $placement : [$placement]);
    foreach ($placements as $item) {
      if (!is_array($item)) {
        continue;
      }
      $model['placements'][] = $item;
      foreach ($local_hexes as $hex) {
        $model['occupancy'][RoomPlacementTransformer::hexKey($hex)] = [$item['placement_id']];
      }
    }
    return $model;
  }

  private function stairElevation(int $level, int $other_level, int $index): int {
    return $level > $other_level ? -5 * $index : 20 - (5 * $index);
  }

  private function connectorId(string $world_id, int $from_level, string $from_h3, int $to_level, string $to_h3): string {
    return 'stair-level-' . substr(hash('sha256', implode('|', [
      $world_id,
      (string) $from_level,
      $from_h3,
      (string) $to_level,
      $to_h3,
    ])), 0, 32);
  }

  private function groundRoom(string $room_id, string $anchor, array $local_hexes): array {
    return [
      'room_id' => $room_id,
      'metadata' => ['district_footprint_anchor' => $anchor],
      'hexes' => array_map(static fn(array $hex): array => $hex + [
        'terrain_type' => 'dirt',
        'elevation_ft' => 0,
      ], $local_hexes),
    ];
  }

  private function groundPlacement(string $placement_id, string $room_id, string $version_id): array {
    return [
      'placement_id' => $placement_id,
      'room_id' => $room_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'resolved' => TRUE,
      'label' => $room_id,
    ];
  }

  private function draft(
    string $draft_id,
    string $dungeon_id,
    int $level_id,
    string $origin_cell,
    int $revision,
    string $world_id,
    string $kind
  ): array {
    $origin = H3SpatialHelper::h3CellCenter($origin_cell);
    return [
      'draft_id' => $draft_id,
      'revision' => $revision,
      'status' => 'active',
      'dungeon' => [
        'dungeon_id' => $dungeon_id,
        'kind' => $kind,
        'metadata' => [
          'world_id' => $world_id,
          'level_id' => $level_id,
          'h3_origin' => ['latitude' => $origin['latitude'], 'longitude' => $origin['longitude']],
        ],
      ],
    ];
  }

  private function profile(array $hexes, int $first_elevation): array {
    $profile = [];
    foreach ($hexes as $index => $hex) {
      $profile[] = $hex + ['elevation_ft' => $first_elevation - (5 * $index)];
    }
    return $profile;
  }

}
