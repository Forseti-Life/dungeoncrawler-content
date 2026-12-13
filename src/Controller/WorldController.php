<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\Component\Utility\Html;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller for the World/Lore page.
 */
class WorldController extends ControllerBase {

  /**
   * Generated-image table namespace for world page assets.
   */
  private const WORLD_PAGE_ASSET_TABLE = 'dc_world_page_assets';

  /**
   * Generated image repository.
   */
  protected GeneratedImageRepository $imageRepository;

  protected ?Connection $database;

  /**
   * Constructs the world controller.
   */
  public function __construct(GeneratedImageRepository $image_repository, ?Connection $database = NULL) {
    $this->imageRepository = $image_repository;
    $this->database = $database;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('database'),
    );
  }

  /**
   * Display the world and lore information.
   *
   * @return array
   *   A render array for the world page.
   */
  public function index() {
    $build = [];

    $build['storyline_globe'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['world-storyline-globe', 'mb-5'],
        'data-world-storyline-globe' => '',
      ],
      'header' => [
        '#markup' => '<div class="world-storyline-globe__header">
          <div>
            <span class="world-storyline-globe__eyebrow">Canonical world density</span>
            <h2>Storylines Across the World</h2>
            <p>Rotate and zoom the globe, or choose an H3 resolution to compare where published storylines are concentrated.</p>
          </div>
          <a class="btn btn-outline-warning" href="' . Url::fromRoute('dungeoncrawler_content.storyline_management')->toString() . '">Open Storyline Library</a>
        </div>',
      ],
      'toolbar' => [
        '#markup' => Markup::create('<div class="world-storyline-globe__toolbar">
          <label>World
            <select data-world-storyline-world>
              <option value="Forseti" selected>Forseti</option>
            </select>
          </label>
          <label>Level
            <select data-world-storyline-level>
              <option value="0" selected>Level 0</option>
            </select>
          </label>
          <label>H3 resolution
            <select data-world-storyline-resolution>
              <option value="auto">Auto</option>
              <option value="5">R5</option>
              <option value="6">R6</option>
              <option value="7" selected>R7</option>
              <option value="8">R8</option>
              <option value="9">R9</option>
              <option value="10">R10</option>
              <option value="11">R11</option>
              <option value="12">R12</option>
              <option value="13">R13</option>
            </select>
          </label>
          <output class="world-storyline-globe__level" data-world-storyline-h3-level aria-live="polite">H3 R7 · Manual</output>
          <label>Zoom
            <select data-world-storyline-zoom>
              <option value="auto" selected>TBD</option>
              <option value="1">1</option>
              <option value="2">2</option>
              <option value="3">3</option>
              <option value="4">4</option>
              <option value="5">5</option>
              <option value="6">6</option>
              <option value="7">7</option>
              <option value="8">8</option>
            </select>
          </label>
          <div class="world-storyline-globe__actions" role="group" aria-label="Globe view controls">
            <button type="button" data-world-storyline-highest-density>Highest density</button>
          </div>
        </div>'),
      ],
      'summary' => [
        '#markup' => '<div class="world-storyline-globe__summary" data-world-storyline-summary aria-live="polite">Loading canonical storyline locations…</div>',
      ],
      'canvas' => [
        '#markup' => '<div class="world-storyline-globe__canvas" data-world-storyline-canvas aria-label="Interactive 3D globe showing storyline density"></div>',
      ],
      'legend' => [
        '#markup' => '<div class="world-storyline-globe__legend" data-world-storyline-legend></div>',
      ],
      'details' => [
        '#markup' => '<aside class="world-storyline-globe__details" data-world-storyline-details aria-live="polite">
          <strong>Select a hex</strong>
          <span>Click any highlighted H3 cell to inspect its storylines.</span>
        </aside>',
      ],
      'hint' => [
        '#markup' => '<p class="world-storyline-globe__hint">Drag to rotate · scroll or use buttons to zoom · finer H3 resolutions reveal more precise district locations</p>',
      ],
    ];

    $build['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['world-intro', 'mb-5']],
      'content' => [
        '#markup' => '<div class="card bg-dark text-light border-warning">
          <div class="card-body">
            <h2 class="card-title">The Living Multiverse</h2>
            <p class="lead">Montinuity is an <a href="https://github.com/Forseti-Life/dungeoncrawler-content">open-source</a> virtual tabletop and an alternative to Foundry Virtual Tabletop, with a vision of a multiverse built and sustained by the people who inhabit it. Anyone, anywhere, could host a world, a campaign, a character, or any other object, and share it with others running the system.</p>
            <p>Software comes and goes. Players come and go. Ideas are forever.</p>
            <p>This page describes the future we are working toward, not a promise that every capability is available today.</p>
          </div>
        </div>',
      ],

    ];

    $build['lore'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['world-lore', 'row', 'g-4']],
    ];

    $sections = [
      [
        'slug' => 'shard-campaigns',
        'title' => 'Worlds Hosted by Anyone',
        'content' => 'Imagine a world or campaign hosted by its creator, wherever they are. Each community can nurture its own setting, history, and adventures without depending on a single central host.',
      ],
      [
        'slug' => 'continuity-anchors',
        'title' => 'A Network of Peers',
        'content' => 'The vision is a network of independent hosts sharing data objects with one another: actors, settings, storylines, and whatever else their communities create. Each host can contribute to a larger multiverse while remaining its own place.',
      ],
      [
        'slug' => 'forked-agents',
        'title' => 'Actors Without Borders',
        'content' => 'Anyone could build an actor representing whatever they imagine: a character, a creature, or something entirely new. Those actors could be free to roam among participating worlds, encounter new stories, and grow beyond their place of origin.',
      ],
      [
        'slug' => 'cross-world-transit',
        'title' => 'Ideas That Travel',
        'content' => 'A setting, storyline, or object need not end with one campaign or one server. By sharing and building on creations across hosts, communities could carry ideas into new worlds and give them new life.',
      ],
      [
        'slug' => 'setting-drift',
        'title' => 'Open Source, Open Possibilities',
        'content' => 'Open source invites anyone to run, study, and improve the system. Different communities can imagine different kinds of worlds, from fantasy to science fiction to places no one has dreamed up yet.',
      ],
      [
        'slug' => 'living-histories',
        'title' => 'A Living Multiverse',
        'content' => 'The hope is a mesh of self-sustaining universes in the virtual digital realm, connected by the people and ideas they share. If the network grows large enough to take on a life of its own, who knows what it could become?',
      ],
    ];

    $backgrounds = $this->imageRepository->loadImagesForObjects(
      self::WORLD_PAGE_ASSET_TABLE,
      array_column($sections, 'slug'),
      NULL,
      'background',
      'original'
    );

    foreach ($sections as $section) {
      $image_row = $backgrounds[$section['slug']] ?? NULL;
      $image_url = is_array($image_row) ? $this->imageRepository->resolveClientUrl($image_row) : NULL;

      $card_attributes = [
        'class' => [
          'card',
          'h-100',
          'text-light',
          'border-secondary',
          'world-lore-card',
          'world-lore-card--' . $section['slug'],
        ],
      ];
      if ($image_url !== NULL) {
        $card_attributes['class'][] = 'world-lore-card--has-image';
        $card_attributes['style'] = '--world-card-image: url(\'' . Html::escape($image_url) . '\');';
      }

      $build['lore'][] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['col-md-6', 'col-lg-4']],
        'card' => [
          '#type' => 'container',
          '#attributes' => $card_attributes,
          'body' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['card-body', 'world-lore-card__body']],
            'title' => [
              '#type' => 'html_tag',
              '#tag' => 'h3',
              '#attributes' => ['class' => ['card-title']],
              '#value' => $section['title'],
            ],
            'content' => [
              '#type' => 'html_tag',
              '#tag' => 'p',
              '#attributes' => ['class' => ['card-text']],
              '#value' => $section['content'],
            ],
          ],
        ],
      ];
    }

    $build['call_to_action'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cta', 'mt-5', 'text-center']],
      'content' => [
        '#markup' => '<div class="card bg-warning text-dark">
          <div class="card-body">
            <h3 class="card-title">Start exploring</h3>
            <p class="card-text">Explore the campaigns and game flow available today, and imagine the worlds we can build together.</p>
            <div class="d-grid gap-3 d-sm-flex justify-content-center">
              <a href="' . Url::fromRoute('dungeoncrawler_content.campaigns')->toString() . '" class="btn btn-dark btn-lg">View Campaigns</a>
              <a href="' . Url::fromRoute('dungeoncrawler_content.world_game_flow')->toString() . '" class="btn btn-outline-dark btn-lg">View Game Flow</a>
            </div>
          </div>
        </div>',
      ],
    ];

    $build['#attached']['library'][] = 'dungeoncrawler_content/game-cards';
    $build['#attached']['library'][] = 'dungeoncrawler_content/world-storyline-globe';
    $build['#attached']['drupalSettings']['dungeoncrawlerWorldStorylineGlobe'] = [
      'dataUrl' => Url::fromRoute('dungeoncrawler_content.world_storyline_density')->toString(),
      'explorerUrl' => Url::fromRoute('dungeoncrawler_content.storyline_explorer')->toString(),
    ];

    return $build;
  }

  /**
   * Public H3 aggregates for the storyline globe.
   */
  public function storylineDensity(): JsonResponse {
    if (!($this->database instanceof Connection)) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_storyline_density_unavailable',
          'message' => 'Storyline density storage is unavailable.',
        ],
      ], 503);
    }

    $storyline_rows = $this->database->select('dc_canonical_storylines', 's')
      ->fields('s', ['template_id', 'name', 'template_data'])
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $district_rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'dungeon_data', 'publication_status'])
      ->condition('publication_status', 'published')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $response = new JsonResponse($this->buildStorylineDensityPayload($storyline_rows, $district_rows));
    $response->headers->set('Cache-Control', 'public, max-age=300');
    return $response;
  }

  /**
   * Aggregate canonical storyline district locations at H3 resolutions 5-13.
   */
  protected function buildStorylineDensityPayload(array $storyline_rows, array $district_rows): array {
    $districts = [];
    foreach ($district_rows as $row) {
      $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE);
      $metadata = is_array($payload['metadata'] ?? NULL) ? $payload['metadata'] : [];
      $origin = is_array($metadata['h3_origin'] ?? NULL) ? $metadata['h3_origin'] : [];
      $dungeon_id = trim((string) ($row['dungeon_id'] ?? ''));
      if ($dungeon_id === ''
        || !is_numeric($origin['latitude'] ?? NULL)
        || !is_numeric($origin['longitude'] ?? NULL)) {
        continue;
      }
      $districts[$dungeon_id] = [
        'dungeon_id' => $dungeon_id,
        'latitude' => (float) $origin['latitude'],
        'longitude' => (float) $origin['longitude'],
        'world_id' => trim((string) ($metadata['world_id'] ?? '')),
        'level_id' => (int) ($metadata['level_id'] ?? 0),
      ];
    }

    $aggregates = array_fill_keys(range(5, 13), []);
    $world_level_storyline_ids = [];
    foreach ($storyline_rows as $storyline_row) {
      $template_id = trim((string) ($storyline_row['template_id'] ?? ''));
      $template_data = json_decode((string) ($storyline_row['template_data'] ?? ''), TRUE);
      if ($template_id === '' || !is_array($template_data)) {
        continue;
      }
      $dungeon_ids = $this->collectStorylineDungeonIds($template_data);
      foreach ($dungeon_ids as $dungeon_id) {
        $district = $districts[$dungeon_id] ?? NULL;
        if ($district === NULL) {
          continue;
        }
        for ($resolution = 5; $resolution <= 13; $resolution++) {
          $cell = H3SpatialHelper::latLngToH3Index(
            $district['latitude'],
            $district['longitude'],
            $resolution,
          );
          $entry = &$aggregates[$resolution][$cell];
          $entry ??= [
            'h3_index' => $cell,
            'resolution' => $resolution,
            'storylines' => [],
            'storylines_by_level' => [],
            'storylines_by_world_level' => [],
            'districts' => [],
            'districts_by_level' => [],
            'districts_by_world_level' => [],
            'world_ids' => [],
            'level_ids' => [],
          ];
          $entry['storylines'][$template_id] = [
            'template_id' => $template_id,
            'name' => (string) ($storyline_row['name'] ?? $template_id),
          ];
          $level_key = (string) $district['level_id'];
          $world_key = $district['world_id'] !== '' ? $district['world_id'] : 'default';
          $entry['storylines_by_level'][$level_key][$template_id] = $entry['storylines'][$template_id];
          $entry['storylines_by_world_level'][$world_key][$level_key][$template_id] = $entry['storylines'][$template_id];
          $entry['districts'][$dungeon_id] = [
            'dungeon_id' => $dungeon_id,
            'world_id' => $district['world_id'],
            'level_id' => $district['level_id'],
          ];
          $entry['districts_by_level'][$level_key][$dungeon_id] = $entry['districts'][$dungeon_id];
          $entry['districts_by_world_level'][$world_key][$level_key][$dungeon_id] = $entry['districts'][$dungeon_id];
          $world_level_storyline_ids[$world_key][$level_key][$template_id] = TRUE;
          if ($district['world_id'] !== '') {
            $entry['world_ids'][$district['world_id']] = TRUE;
          }
          $entry['level_ids'][(string) $district['level_id']] = TRUE;
          unset($entry);
        }
      }
    }

    $resolutions = [];
    $all_storyline_ids = array_fill_keys(array_values(array_filter(array_map(
      static fn(array $row): string => trim((string) ($row['template_id'] ?? '')),
      $storyline_rows,
    ))), TRUE);
    foreach ($aggregates as $resolution => $entries) {
      $occupied_cells = array_keys($entries);
      $context_radius = $resolution <= 7 ? 3 : ($resolution <= 10 ? 2 : 1);
      foreach ($occupied_cells as $occupied_cell) {
        foreach (H3SpatialHelper::h3GridDisk($occupied_cell, $context_radius) as $context_cell) {
          $entries[$context_cell] ??= [
            'h3_index' => $context_cell,
            'resolution' => $resolution,
            'storylines' => [],
            'storylines_by_level' => [],
            'storylines_by_world_level' => [],
            'districts' => [],
            'districts_by_level' => [],
            'districts_by_world_level' => [],
            'world_ids' => [],
            'level_ids' => [],
          ];
        }
      }
      $features = [];
      foreach ($entries as $entry) {
        $center = H3SpatialHelper::h3CellCenter($entry['h3_index']);
        $polar_marker = abs($center['latitude']) > 85.0;
        $boundary = $polar_marker
          ? $this->polarMarkerBoundary($center, (int) $entry['resolution'])
          : array_map(
            static function (array $vertex) use ($center): array {
              $longitude = rad2deg($vertex['longitude_radians']);
              $delta = fmod($longitude - $center['longitude'] + 540.0, 360.0) - 180.0;
              return [
                $center['longitude'] + $delta,
                rad2deg($vertex['latitude_radians']),
              ];
            },
            H3SpatialHelper::h3CellBoundary($entry['h3_index']),
          );
        if ($boundary !== []) {
          $boundary[] = $boundary[0];
        }
        $storylines = array_values($entry['storylines']);
        $district_list = array_values($entry['districts']);
        $levels = [];
        $level_keys = array_values(array_unique(array_merge(
          array_keys($entry['storylines_by_level']),
          array_keys($entry['districts_by_level']),
        )));
        sort($level_keys, SORT_NUMERIC);
        foreach ($level_keys as $level_key) {
          $level_storylines = array_values($entry['storylines_by_level'][$level_key] ?? []);
          $level_districts = array_values($entry['districts_by_level'][$level_key] ?? []);
          usort($level_storylines, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
          usort($level_districts, static fn(array $a, array $b): int => strcmp($a['dungeon_id'], $b['dungeon_id']));
          $levels[(string) $level_key] = [
            'count' => count($level_storylines),
            'district_count' => count($level_districts),
            'storylines' => $level_storylines,
            'districts' => $level_districts,
          ];
        }
        $worlds = [];
        $world_keys = array_values(array_unique(array_merge(
          array_keys($entry['storylines_by_world_level']),
          array_keys($entry['districts_by_world_level']),
        )));
        sort($world_keys, SORT_STRING);
        foreach ($world_keys as $world_key) {
          $world_levels = [];
          $world_level_keys = array_values(array_unique(array_merge(
            array_keys($entry['storylines_by_world_level'][$world_key] ?? []),
            array_keys($entry['districts_by_world_level'][$world_key] ?? []),
          )));
          sort($world_level_keys, SORT_NUMERIC);
          foreach ($world_level_keys as $world_level_key) {
            $world_storylines = array_values($entry['storylines_by_world_level'][$world_key][$world_level_key] ?? []);
            $world_districts = array_values($entry['districts_by_world_level'][$world_key][$world_level_key] ?? []);
            usort($world_storylines, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
            usort($world_districts, static fn(array $a, array $b): int => strcmp($a['dungeon_id'], $b['dungeon_id']));
            $world_levels[(string) $world_level_key] = [
              'count' => count($world_storylines),
              'district_count' => count($world_districts),
              'storylines' => $world_storylines,
              'districts' => $world_districts,
            ];
          }
          $worlds[$world_key] = $world_levels;
        }
        usort($storylines, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        usort($district_list, static fn(array $a, array $b): int => strcmp($a['dungeon_id'], $b['dungeon_id']));
        $features[] = [
          'type' => 'Feature',
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [$boundary],
          ],
          'properties' => [
            'h3_index' => $entry['h3_index'],
            'resolution' => $entry['resolution'],
            'polar_marker' => $polar_marker,
            'count' => count($storylines),
            'district_count' => count($district_list),
            'center' => $center,
            'storylines' => $storylines,
            'districts' => $district_list,
            'levels' => $levels,
            'worlds' => $worlds,
            'world_ids' => array_keys($entry['world_ids']),
            'level_ids' => array_map('intval', array_keys($entry['level_ids'])),
          ],
        ];
      }
      usort(
        $features,
        static fn(array $a, array $b): int => ($b['properties']['count'] <=> $a['properties']['count'])
          ?: strcmp($a['properties']['h3_index'], $b['properties']['h3_index']),
      );
      $represented_storyline_ids = [];
      foreach ($features as $feature) {
        foreach ((array) ($feature['properties']['storylines'] ?? []) as $storyline) {
          $represented_storyline_ids[(string) ($storyline['template_id'] ?? '')] = TRUE;
        }
      }
      $missing_storyline_ids = array_values(array_diff(
        array_keys($all_storyline_ids),
        array_keys($represented_storyline_ids),
      ));
      sort($missing_storyline_ids, SORT_STRING);
      $resolutions[(string) $resolution] = [
        'resolution' => $resolution,
        'cell_count' => count($occupied_cells),
        'display_cell_count' => count($features),
        'context_cell_count' => count($features) - count($occupied_cells),
        'total_storyline_count' => count($all_storyline_ids),
        'represented_storyline_count' => count($represented_storyline_ids),
        'missing_storyline_count' => count($missing_storyline_ids),
        'missing_storyline_ids' => $missing_storyline_ids,
        'max_count' => max([0, ...array_map(
          static fn(array $feature): int => (int) $feature['properties']['count'],
          $features,
        )]),
        'features' => $features,
      ];
    }

    $available_worlds = array_keys($world_level_storyline_ids);
    sort($available_worlds, SORT_STRING);
    $world_levels = [];
    $world_storyline_counts = [];
    foreach ($world_level_storyline_ids as $world_id => $levels_by_id) {
      $levels = array_map('intval', array_keys($levels_by_id));
      sort($levels, SORT_NUMERIC);
      $world_levels[$world_id] = $levels;
      foreach ($levels_by_id as $level_id => $storyline_ids) {
        $world_storyline_counts[$world_id][(string) $level_id] = count($storyline_ids);
      }
    }
    $default_world = in_array('Forseti', $available_worlds, TRUE)
      ? 'Forseti'
      : ($available_worlds[0] ?? 'default');
    $default_levels = $world_levels[$default_world] ?? [0];

    return [
      'generated_at' => time(),
      'minimum_resolution' => 5,
      'maximum_resolution' => 13,
      'storyline_count' => count($storyline_rows),
      'district_count' => count($districts),
      'available_worlds' => $available_worlds,
      'default_world' => $default_world,
      'world_levels' => $world_levels,
      'default_level' => in_array(0, $default_levels, TRUE) ? 0 : ($default_levels[0] ?? 0),
      'world_storyline_counts' => $world_storyline_counts,
      'resolutions' => $resolutions,
    ];
  }

  /**
   * A compact six-sided display marker for H3 cells around a geographic pole.
   *
   * Globe polygon triangulation cannot safely render an H3 boundary that
   * intentionally surrounds the pole and crosses every longitude. The marker
   * keeps the canonical center and identity while avoiding a globe-spanning
   * fill; nonpolar cells continue to use exact H3 boundaries.
   */
  private function polarMarkerBoundary(array $center, int $resolution): array {
    $scale = max(0.0, $resolution - 5);
    $latitude_radius = max(0.002, 0.08 * (0.7 ** $scale));
    $longitude_radius = max(0.01, 0.35 * (0.7 ** $scale));
    $boundary = [];
    for ($point = 0; $point < 6; $point++) {
      $angle = ($point * M_PI / 3.0) - (M_PI / 6.0);
      $boundary[] = [
        $center['longitude'] + cos($angle) * $longitude_radius,
        max(-89.999, min(89.999, $center['latitude'] + sin($angle) * $latitude_radius)),
      ];
    }
    return $boundary;
  }

  /**
   * Collect unique published district references from a canonical template.
   *
   * @return array<int, string>
   */
  private function collectStorylineDungeonIds(array $value): array {
    $ids = [];
    $walk = static function (mixed $node) use (&$walk, &$ids): void {
      if (!is_array($node)) {
        return;
      }
      if (($node['asset_type'] ?? NULL) === 'dungeon') {
        $id = trim((string) ($node['asset_id'] ?? ''));
        if ($id !== '') {
          $ids[$id] = TRUE;
        }
      }
      foreach ($node as $child) {
        $walk($child);
      }
    };
    $walk($value);
    $result = array_keys($ids);
    sort($result, SORT_STRING);
    return $result;
  }

}
