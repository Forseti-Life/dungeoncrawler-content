<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Original, fixed city-building obstacle definitions.
 */
final class CityBuildingCatalog {

  /**
   * Builds schema-shaped catalog entries from axial-cell silhouettes.
   *
   * @return list<array<string, mixed>>
   *   Canonical obstacle payloads.
   */
  public static function definitions(): array {
    $shapes = [
      ['row_house', 'Row house', 'A narrow attached home with a pitched roof.', ['####', '####', '####', '####']],
      ['small_home', 'Small detached home', 'A compact freestanding home.', ['#####', '#####', '#####', '#####']],
      ['large_home', 'Large detached home', 'A broad residence with a substantial roof.',
        ['######', '######', '######', '######', '######'],
      ],
      ['street_shop', 'Street shop', 'A shopfront and its attached workrooms.',
        ['######', '######', '######', '######'],
      ],
      ['corner_shop', 'Corner shop', 'A shop whose rear wing turns along the street.',
        ['######', '######', '###...', '###...', '###...'],
      ],
      ['workshop', 'Workshop', 'A long work hall for a city trade.', ['########', '########', '########', '########']],
      ['warehouse', 'Warehouse', 'A broad covered storehouse for bulk goods.',
        ['#########', '#########', '#########', '#########', '#########', '#########'],
      ],
      ['courtyard_building', 'Courtyard building', 'Three wings surrounding an open courtyard.',
        ['#######', '#######', '##...##', '##...##', '##...##', '##...##'],
      ],
      ['angled_house', 'Angled house', 'A residence with an offset wing.',
        ['####....', '####....', '####....', '########', '########', '########'],
      ],
      ['tenement_block', 'Tenement block', 'A dense block of attached dwellings.',
        ['##########', '##########', '##########', '##########', '##########', '##########'],
      ],
    ];
    $definitions = [];
    foreach ($shapes as [$suffix, $label, $description, $rows]) {
      $footprint = [];
      foreach ($rows as $r => $row) {
        foreach (str_split($row) as $q => $cell) {
          if ($cell === '#') {
            $footprint[] = ['q' => $q, 'r' => $r];
          }
        }
      }
      $definitions[] = [
        'object_id' => 'city_building_' . $suffix,
        'label' => $label,
        'category' => 'custom',
        'description' => $description,
        'movable' => FALSE,
        'stackable' => FALSE,
        'footprint' => $footprint,
        'movement' => ['passable' => FALSE, 'blocks_movement' => TRUE, 'cost_multiplier' => 999],
        'tags' => ['city', 'building', 'district_infill'],
      ];
    }
    return $definitions;
  }

  /**
   * Installs missing entries without overwriting existing definitions.
   */
  public static function install(CanonicalDefinitionService $definitions): int {
    $created = 0;
    foreach (self::definitions() as $payload) {
      $id = $payload['object_id'];
      if ($definitions->currentVersion('obstacle', $id) !== NULL) {
        $existing = $definitions->loadCanonicalEntry('obstacle', $id);
        if ($existing['schema_data'] != $payload) {
          throw new \DomainException('city_building_definition_conflict:' . $id);
        }
        continue;
      }
      $definitions->saveDefinition('obstacle', NULL, $payload);
      $created++;
    }
    return $created;
  }

}
