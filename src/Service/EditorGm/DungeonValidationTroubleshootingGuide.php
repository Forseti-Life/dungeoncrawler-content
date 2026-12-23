<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

/**
 * One current Dungeon Editor problem and its native resolution path.
 */
final class DungeonValidationTroubleshootingGuide {

  public const REQUIRED_TOOLS = [
    'placement_overlap' => 'reflow_dungeon',
    'district_street_missing' => 'build_district_street',
    'district_street_ambiguous' => 'plan_dungeon_commands',
    'district_building_no_street_access' => 'plan_district_buildings',
    'district_infill_overlap' => 'prepare_district_navigation',
    'district_infill_disconnected' => 'prepare_district_navigation',
    'district_infill_port_blocked' => 'prepare_district_navigation',
    'district_footprint_origin_mismatch' => 'build_district_street',
    'district_standard_hex_count' => 'resize_room',
    'district_r10_shape_mismatch' => 'build_district_street',
    'district_h3_origin_missing' => 'plan_dungeon_commands',
    'district_r10_id_conflict' => 'plan_dungeon_commands',
    'district_r10_id_missing' => 'plan_dungeon_commands',
    'district_r10_parent_mismatch' => 'build_district_street',
    'district_level_transition_missing' => 'repair_district_level_transition',
    'district_level_transition_endpoint_missing' => 'create_paired_district_stairs',
    'district_level_transition_path_invalid' => 'create_paired_district_stairs',
    'district_level_transition_terrain_invalid' => 'create_paired_district_stairs',
    'district_level_transition_elevation_invalid' => 'create_paired_district_stairs',
    'district_level_transition_connector_invalid' => 'create_paired_district_stairs',
    'district_level_transition_connector_duplicate' => 'plan_dungeon_commands',
    'district_level_transition_legacy_connector' => 'plan_dungeon_commands',
    'district_level_transition_object_invalid' => 'create_paired_district_stairs',
    'district_level_transition_adjacent_missing' => 'ensure_adjacent_district_transition',
    'district_surface_not_compiled' => 'publish_dungeon_version',
    'district_surface_not_published' => 'publish_dungeon_version',
    'district_surface_compile_failed' => 'plan_dungeon_commands',
    'placement_version_unresolved' => 'plan_dungeon_commands',
    'room_validation_failed' => 'delegate_room_editor_task',
    'site_contents_empty' => 'delegate_room_editor_task',
    'port_link_endpoint_missing' => 'plan_port_links',
    'port_link_direction_invalid' => 'plan_port_links',
    'port_already_linked' => 'plan_port_links',
    'port_link_self_reference' => 'plan_dungeon_commands',
    'dungeon_entrance_missing' => 'plan_dungeon_commands',
    'dungeon_entrance_ambiguous' => 'plan_dungeon_commands',
    'placement_unreachable' => 'prepare_district_navigation',
    'exit_port_dangling' => 'plan_port_links',
    'region_placement_unresolved' => 'plan_dungeon_commands',
    'placement_id_duplicate' => 'plan_dungeon_commands',
    'placement_origin_out_of_bounds' => 'plan_dungeon_commands',
    'rotation_steps_invalid' => 'plan_dungeon_commands',
    'min_items' => 'plan_dungeon_commands',
    'connection_id_duplicate_in_dungeon' => 'plan_port_links',
    'connector_h3_endpoint_missing' => 'delegate_room_editor_task',
    'dungeon_id_invalid' => 'describe_validation_troubleshooting',
    'dungeon_id_reserved' => 'describe_validation_troubleshooting',
    'dungeon_id_scope_mismatch' => 'describe_validation_troubleshooting',
    'story_room_not_placed' => 'delegate_room_editor_task',
    'story_entrance_differs' => 'plan_dungeon_commands',
    'story_entrance_not_placed' => 'plan_dungeon_commands',
    'graph_dangling_reference' => 'plan_dungeon_commands',
  ];

  public static function packet(DungeonEditorGmToolContext $context, ?string $finding_code = NULL): array {
    $validation = $context->validation();
    $model = $context->model();
    $finding = self::selectedFinding($validation, $finding_code);
    if ($finding === []) {
      return [];
    }
    $packet = [
      'surface' => 'dungeon_editor',
      'finding' => $finding,
      'workflow' => 'validation_finding',
      'scope_rule' => 'Resolve only this Dungeon Editor finding and its required dependency.',
      'code_change_required' => FALSE,
    ];
    $code = (string) ($finding['code'] ?? '');
    if (isset(self::REQUIRED_TOOLS[$code])) {
      $packet['required_tool'] = self::REQUIRED_TOOLS[$code];
      $packet['required_first_tool'] = self::REQUIRED_TOOLS[$code];
      $packet['verification'] = sprintf(
        'Run %s only with the finding subjects and revalidate; the %s finding must be gone.',
        self::REQUIRED_TOOLS[$code],
        $code,
      );
    }
    if ($code === 'district_surface_not_compiled'
      || $code === 'district_surface_not_published') {
      $packet['workflow'] = 'surface_publication_gate';
      $packet['required_first_tool'] = NULL;
      $packet['required_tool'] = 'publish_dungeon_version';
      $packet['prerequisites'] = [
        'Resolve every placed-room validation finding.',
        'Resolve every district H3 or surface compile finding.',
        'Revalidate with no remaining compile or room errors.',
      ];
      $packet['verification'] = 'Publish only after all compile and room findings are clear; revalidate after publication and confirm the campaign surface is current.';
    }
    if ($code === 'district_surface_compile_failed') {
      $packet['workflow'] = 'surface_geometry_repair';
      $packet['required_tool'] = 'plan_dungeon_commands';
      $packet['required_first_tool'] = 'plan_dungeon_commands';
      $packet['prerequisites'] = [
        'Identify the placed room or H3 hex outside the district R10 parent.',
        'Move or resize the placement within the district R10 cell.',
      ];
      $packet['verification'] = 'Revalidate; publish only after surface compilation succeeds and no room-validation errors remain.';
    }
    if ($code === 'district_level_transition_missing') {
      $subject = $finding['subjects'][0] ?? [];
      $packet['suggested_values'] = [
        'other_district_id' => (string) ($subject['dungeon_id'] ?? ''),
        'h3_cells' => array_values(array_filter(array_map(
          static fn(array $row): string => (string) ($row['h3_index_res14'] ?? ''),
          (array) ($finding['subjects'] ?? []),
        ))),
      ];
    }
    if ($code === 'site_contents_empty') {
      $packet['workflow'] = 'empty_site_warning_review';
      $packet['resolution'] = 'Add content if desired, or ask the GM to accept this warning to defer the contents and encounters progress check. The author can also use Review warnings. The decision is reversible and does not waive errors.';
      foreach ((array) ($context->status()['stages'] ?? []) as $stage) {
        if (($stage['stage'] ?? NULL) === 4) {
          $packet['deferred'] = (bool) ($stage['metrics']['empty_site_deferred'] ?? FALSE);
          break;
        }
      }
    }
    if ($code === 'district_building_no_street_access') {
      $street_placements = array_values(array_filter(
        (array) ($model['placements'] ?? []),
        static fn(mixed $placement): bool => is_array($placement)
          && ($placement['room']['room_type'] ?? '') === 'street',
      ));
      $packet = array_replace($packet, [
        'workflow' => 'district_ground_capacity',
        'owner' => 'DungeonEditorService',
        'object' => [
          'type' => 'room',
          'id' => (string) ($street_placements[0]['room_id'] ?? ''),
        ],
        'verification' => 'The building is inside the resized street with a clear walkway, and district validation no longer reports this finding.',
      ]);
      $street_hexes = (int) ($street_placements[0]['room']['hex_count'] ?? 0);
      if ($street_hexes > 0 && $street_hexes * 1.3 <= 50000) {
        $packet['required_tool'] = 'resize_room';
        $packet['required_first_tool'] = 'resize_room';
        $packet['suggested_values'] = ['area_percent' => 130];
      }
      else {
        $packet['required_tool'] = 'plan_district_buildings';
        $packet['required_first_tool'] = 'plan_district_buildings';
        $packet['suggested_values'] = [
          'reflow' => TRUE,
          'street_placement_id' => (string) ($street_placements[0]['placement_id'] ?? ''),
          'buildings' => array_values(array_map(
            static fn(array $placement): array => [
              'room_id' => (string) ($placement['room_id'] ?? ''),
              'label' => (string) ($placement['label'] ?? ''),
            ],
            array_filter(
              (array) ($context->model()['placements'] ?? []),
              static fn(array $placement): bool => ($placement['room']['room_type'] ?? '') !== 'street',
            ),
          )),
        ];
      }
    }
    if ($code === 'story_room_not_placed') {
      $room_id = self::storyRoomNotPlacedId($finding['message'] ?? '');
      $published = self::publishedRoomIds($context->roomLibrary());
      $has_street = (bool) array_filter(
        (array) ($model['placements'] ?? []),
        static fn(mixed $placement): bool => is_array($placement)
          && ($placement['room']['room_type'] ?? '') === 'street',
      );
      $packet = array_replace($packet, [
        'object' => ['type' => 'room', 'id' => $room_id],
        'workflow' => isset($published[$room_id]) ? ($has_street ? 'district_building_placement' : 'room_placement') : 'room_creation_delegation',
        'owner' => isset($published[$room_id]) ? 'DungeonEditorService' : 'RoomEditorGmService',
        'required_tool' => isset($published[$room_id]) ? ($has_street ? 'plan_district_building' : 'plan_dungeon_commands') : 'delegate_room_editor_task',
        'dependency' => isset($published[$room_id])
          ? 'published room'
          : 'create and publish the canonical room before placement',
      ]);
    }
    return $packet;
  }

  private static function selectedFinding(array $validation, ?string $finding_code = NULL): array {
    if ($finding_code !== NULL && $finding_code !== '') {
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        if (is_array($finding) && ($finding['code'] ?? NULL) === $finding_code) {
          return $finding;
        }
      }
      throw new \InvalidArgumentException('validation_finding_not_found:' . $finding_code);
    }
    foreach (['error', 'warning'] as $severity) {
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        if (is_array($finding) && ($finding['severity'] ?? '') === $severity) {
          return $finding;
        }
      }
    }
    return [];
  }

  private static function publishedRoomIds(array $rooms): array {
    $ids = [];
    foreach ($rooms as $room) {
      if (trim((string) ($room['room_id'] ?? '')) !== '') {
        $ids[(string) $room['room_id']] = TRUE;
      }
    }
    return $ids;
  }

  private static function storyRoomNotPlacedId(string $message): string {
    return preg_match('/not placed: ([a-z0-9_-]+)\./', $message, $match) === 1 ? $match[1] : '';
  }

}
