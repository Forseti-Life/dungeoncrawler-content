<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map\Projector;

use Drupal\dungeoncrawler_content\Service\Map\MapSceneAssembler;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Projects world storyline density payloads into canonical map scenes.
 */
final class WorldMapSceneProjector {

  public function __construct(
    private readonly MapSceneAssembler $assembler,
  ) {}

  public function project(array $density, array $options = []): array {
    $allowed = (bool) ($options['allowed'] ?? TRUE);
    $context_id = trim((string) ($options['context_id'] ?? $density['world_id'] ?? 'world'));
    if ($context_id === '') {
      throw new \UnexpectedValueException('world_map_projection_context_missing');
    }
    $campaign_id = max(0, (int) ($options['campaign_id'] ?? $density['campaign_id'] ?? 0));
    $cells = [];
    $placements = [];
    $assets = [];

    $features = $density['resolutions']['14']['features'] ?? $density['resolutions'][14]['features'] ?? [];
    foreach ((array) $features as $feature) {
      $properties = is_array($feature['properties'] ?? NULL) ? $feature['properties'] : $feature;
      $h3 = strtolower(trim((string) ($properties['h3_index'] ?? '')));
      if (!preg_match('/^[0-9a-f]{15}$/', $h3)) {
        continue;
      }
      $cell_key = 'h3:' . $h3;
      if (!isset($cells[$cell_key])) {
        $cells[$cell_key] = [
          'cell_key' => $cell_key,
          'visible' => TRUE,
          'tags' => ['storyline_density'],
        ];
      }
      $count = (int) ($properties['count'] ?? 0);
      if ($count <= 0) {
        continue;
      }
      $center = H3SpatialHelper::h3CellCenter($h3);
      $placements[] = [
        'placement_id' => 'marker:density:' . $h3,
        'kind' => 'marker',
        'position' => [
          'x' => (float) $center['longitude'],
          'y' => (float) $center['latitude'],
        ],
        'label' => mb_substr('storylines:' . $count, 0, 200),
        'interactive' => FALSE,
      ];
    }

    foreach ((array) ($density['districts'] ?? []) as $district) {
      if (!is_array($district)) {
        continue;
      }
      $name = trim((string) ($district['name'] ?? $district['dungeon_id'] ?? ''));
      if ($name === '') {
        continue;
      }
      if (!isset($district['latitude'], $district['longitude'])) {
        throw new \UnexpectedValueException('world_map_projection_district_coordinates_missing:' . $name);
      }
      $latitude = (float) $district['latitude'];
      $longitude = (float) $district['longitude'];
      if (!is_finite($latitude) || !is_finite($longitude)) {
        throw new \UnexpectedValueException('world_map_projection_district_coordinates_invalid:' . $name);
      }
      $placements[] = [
        'placement_id' => $this->safeId('marker:district:' . (string) ($district['dungeon_id'] ?? $name)),
        'kind' => 'marker',
        'position' => ['x' => $longitude, 'y' => $latitude],
        'label' => mb_substr($name, 0, 200),
        'interactive' => TRUE,
        'hit_area' => ['shape' => 'circle', 'width' => 24, 'height' => 24],
      ];
    }

    return $this->assembler->assemble([
      'scene_id' => 'world:' . $context_id,
      'revision' => max(1, (int) ($options['revision'] ?? 1)),
      'profile' => 'world_map',
      'context_id' => $context_id,
      'campaign_id' => $campaign_id,
      'domain' => 'h3',
      'capabilities' => [
        'edit' => FALSE,
        'source_art' => FALSE,
        'fog_of_war' => FALSE,
        'tokens' => TRUE,
      ],
      'cells' => array_values($cells),
      'placements' => $this->uniquePlacements($placements),
      'assets' => $assets,
    ]);
  }

  private function safeId(string $value): string {
    $id = preg_replace('/[^A-Za-z0-9:._-]/', '-', $value);
    return $id !== '' ? $id : 'marker';
  }

  private function uniquePlacements(array $placements): array {
    $seen = [];
    $unique = [];
    foreach ($placements as $placement) {
      $base = $placement['placement_id'];
      $id = $base;
      $n = 2;
      while (isset($seen[$id])) {
        $id = $base . '-' . $n++;
      }
      $seen[$id] = TRUE;
      $placement['placement_id'] = $id;
      $unique[] = $placement;
    }
    return $unique;
  }

}
