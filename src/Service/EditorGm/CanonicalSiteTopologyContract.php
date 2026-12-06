<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

/**
 * Shared location-boundary contract for editor and storyline GM surfaces.
 */
final class CanonicalSiteTopologyContract {

  public static function describe(): array {
    return [
      'terminology' => [
        'room' => 'One canonical local space with hexes and boundary ports.',
        'district' => 'One canonical H3 resolution-10 cell (2,401 resolution-14 tactical hexes) in a map context, with one ground footprint and the rooms it owns. Formerly called a dungeon; any site, underground or not, is authored as districts.',
        'setting' => 'A narrative place or locality that may contain one or more districts.',
        'travel_hub' => 'An authored navigation location when a particular route requires one; not a universal district boundary.',
      ],
      'boundary_rule' => 'Assign each room to exactly one owning district: the district whose cell holds most of its hexes. A street or road does not by itself require a separate district.',
      'cross_border_rule' => [
        'Rooms may extend across district borders; objects and placeables bind to H3 hexes, not to district edges.',
        'Every room hex is indexed by its H3 cell and resolution-11 chunk, so a room loads whenever any of its chunks is in range, even from the neighboring district.',
        'A room is never placed in two districts; publish its removal from the old district before placing it in the new one.',
        'Use border-spanning roads and buildings to make adjacent districts read as one continuous street.',
      ],
      'same_district_process' => [
        'Place each room as an exact published room version in one district.',
        'Use the District Editor connectivity rules, including nested rooms and street access where applicable.',
        'Designate one level entrance.',
        'Validate that every placement is reachable from that entrance.',
      ],
      'separate_district_process' => [
        'Create or reuse separate districts where the authored H3 cells require them.',
        'Preserve each district and room identity and its actual spatial context.',
        'Do not require a hub, gateway, or waypoint merely to walk across an adjacent district boundary.',
        'Adjacent districts in the same map context load by chunk range and the party walks across their shared border.',
        'Use existing navigation owners for authored quick-travel routes; waypoint support is planned, not implemented.',
      ],
      'validation_stages' => [
        'district_publication' => [
          'Resolve every room to an exact published version and placement.',
          'Require one level entrance and internal reachability for every placement.',
        ],
        'storyline_publication' => [
          'Bind every authored room to its owning district.',
          'Validate each room against its declared published district without assuming every site uses a travel hub.',
        ],
        'campaign_attachment' => [
          'Reuse or instantiate every published district.',
          'Validate existing authored connectors and their endpoints through their navigation owners.',
          'Do not represent planned waypoints as implemented runtime behavior.',
        ],
      ],
      'example' => [
        'locality' => 'Absalom',
        'hub' => 'Optional quick-travel location, not a required walking gateway.',
        'districts' => [
          'A central district with its street and buildings.',
          'A neighboring district with its own ground and rooms, sharing a road that spans the border.',
        ],
        'valid_route' => 'Walk across authorized, ready, passable adjacent district cells.',
        'invalid_route' => 'Treating adjacent H3 cells alone as permission or proof of a walkable route.',
      ],
    ];
  }

}
