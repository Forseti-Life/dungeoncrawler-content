<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;

/**
 * Authors a connected stair slope on a district's ground.
 */
final class CreateDistrictSlopeSetTool implements EditorGmToolInterface {

  public function __construct(private readonly CanonicalRoomBuildService $rooms) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'create_district_slope_set',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Create a connected run of generic stairs on the district ground. Supply 3 to 100 adjacent hexes in order with explicit elevation_ft values from -50 to 200; elevations must rise or fall monotonically. The tool publishes one room version with stairs terrain and those elevations, then returns the repin command plan. Uphill arrows are derived from neighboring elevations; this tool does not create cross-district movement connectors.',
      TRUE,
      'CanonicalRoomBuildService::createSlopeSet()',
      [
        EditorGmToolDefinition::argument('street_placement_id', 'string', TRUE, 'Placement of the district ground (street room).'),
        EditorGmToolDefinition::argument('profile', 'array', TRUE, 'Ordered points [{q, r, elevation_ft}], in district level coordinates. At least three points; each consecutive pair must be adjacent.'),
        EditorGmToolDefinition::argument('reason', 'string', FALSE, 'Publication note.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $dungeon = $context->dungeon();
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      throw new \DomainException('district_slope_requires_district');
    }

    $street = DungeonPlanSteps::placement($context->model(), EditorGmToolContext::requireString($arguments, 'street_placement_id'));
    $raw_profile = $arguments['profile'] ?? NULL;
    if (!is_array($raw_profile) || !array_is_list($raw_profile) || count($raw_profile) < 3 || count($raw_profile) > 100) {
      throw new \InvalidArgumentException('district_slope_profile_invalid');
    }

    $level_coordinates = [];
    foreach ($raw_profile as $point) {
      if (!is_array($point)
        || !is_int($point['q'] ?? NULL)
        || !is_int($point['r'] ?? NULL)
        || !is_int($point['elevation_ft'] ?? NULL)) {
        throw new \InvalidArgumentException('district_slope_profile_point_invalid');
      }
      $level_coordinates[] = ['q' => $point['q'], 'r' => $point['r']];
    }

    $split = DistrictGround::split($context, $street, $level_coordinates);
    if (count($split['paint']) !== count($level_coordinates)) {
      throw new \DomainException('district_slope_profile_must_be_clear_ground');
    }

    $profile = [];
    foreach ($raw_profile as $point) {
      $room_hex = RoomPlacementTransformer::toRoomLocal(
        ['q' => $point['q'], 'r' => $point['r']],
        $street,
      );
      $profile[] = $room_hex + ['elevation_ft' => $point['elevation_ft']];
    }

    $reason = isset($arguments['reason']) ? trim((string) $arguments['reason']) : '';
    $built = $this->rooms->createSlopeSet(
      (string) $street['room_id'],
      $profile,
      $reason !== '' ? $reason : 'District stair slope authored through the Dungeon Editor GM.',
    );
    $direction = $profile[0]['elevation_ft'] < $profile[array_key_last($profile)]['elevation_ft']
      ? 'rises'
      : 'descends';
    return DistrictGround::result(
      $context,
      $street,
      $built,
      ['skipped_under_rooms' => 0, 'skipped_off_ground' => 0],
      sprintf('%d stair hexes; the ordered profile %s by %d ft', count($profile), $direction, abs($profile[0]['elevation_ft'] - $profile[array_key_last($profile)]['elevation_ft'])),
    );
  }

}
