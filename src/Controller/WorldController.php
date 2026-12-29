<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\Component\Utility\Html;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for the World/Lore page.
 */
class WorldController extends ControllerBase {
  private const WORLD_HEATMAP_RESOLUTIONS = [8, 10, 14];

  private const DISTRICT_READINESS_STATUSES = ['pending', 'running', 'ready', 'failed', 'blocked'];

  private const DISTRICT_READINESS_PRIORITY = [
    'failed' => 5,
    'running' => 4,
    'blocked' => 3,
    'pending' => 2,
    'ready' => 1,
  ];

  /**
   * Generated-image table namespace for world page assets.
   */
  private const WORLD_PAGE_ASSET_TABLE = 'dc_world_page_assets';

  /**
   * Generated image repository.
   */
  protected GeneratedImageRepository $imageRepository;

  protected ?Connection $database;
  protected CsrfTokenGenerator $csrfToken;
  protected ?DungeonEditorService $dungeonEditor;
  protected ?DistrictJobRecoveryQueryService $districtJobRecovery;
  protected ?DistrictJobLedger $districtJobLedger;
  protected ?ElevationJobLedger $elevationJobLedger;
  protected ?DistrictGenerationReceiptRepository $districtReceiptRepository;
  protected ?ForestCaveDistrictQueue $forestCaveDistrictQueue;

  /**
   * Constructs the world controller.
   */
  public function __construct(
    GeneratedImageRepository $image_repository,
    CsrfTokenGenerator $csrf_token,
    ?Connection $database = NULL,
    ?DungeonEditorService $dungeon_editor = NULL,
    ?DistrictJobRecoveryQueryService $district_job_recovery = NULL,
    ?DistrictJobLedger $district_job_ledger = NULL,
    ?ElevationJobLedger $elevation_job_ledger = NULL,
    ?DistrictGenerationReceiptRepository $district_receipt_repository = NULL,
    ?ForestCaveDistrictQueue $forest_cave_district_queue = NULL,
  ) {
    $this->imageRepository = $image_repository;
    $this->csrfToken = $csrf_token;
    $this->database = $database;
    $this->dungeonEditor = $dungeon_editor;
    $this->districtJobRecovery = $district_job_recovery;
    $this->districtJobLedger = $district_job_ledger;
    $this->elevationJobLedger = $elevation_job_ledger;
    $this->districtReceiptRepository = $district_receipt_repository;
    $this->forestCaveDistrictQueue = $forest_cave_district_queue;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('csrf_token'),
      $container->get('database'),
      $container->has('dungeoncrawler_content.dungeon_editor')
        ? $container->get('dungeoncrawler_content.dungeon_editor')
        : NULL,
      $container->has('dungeoncrawler_content.district_job_recovery_query')
        ? $container->get('dungeoncrawler_content.district_job_recovery_query')
        : NULL,
      $container->has('dungeoncrawler_content.district_jobs')
        ? $container->get('dungeoncrawler_content.district_jobs')
        : NULL,
      $container->has('dungeoncrawler_content.elevation_job_ledger')
        ? $container->get('dungeoncrawler_content.elevation_job_ledger')
        : NULL,
      $container->has('dungeoncrawler_content.district_generation_receipts')
        ? $container->get('dungeoncrawler_content.district_generation_receipts')
        : NULL,
      $container->has('dungeoncrawler_content.forest_cave_district_queue')
        ? $container->get('dungeoncrawler_content.forest_cave_district_queue')
        : NULL,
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
            <h2>World Heatmaps</h2>
            <p>Compare climate regions at R8, published storylines at R10, or placed-object density at R14.</p>
          </div>
          <div class="world-storyline-globe__actions">
            <a class="btn btn-outline-warning" href="' . Url::fromRoute('dungeoncrawler_content.world_management')->toString() . '">Select a District Location</a>
            <a class="btn btn-outline-warning" href="' . Url::fromRoute('dungeoncrawler_content.storyline_management')->toString() . '">Open Storyline Library</a>
          </div>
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
              <option value="8">R8 · Regions</option>
              <option value="10" selected>R10</option>
              <option value="14">R14 · Placed objects</option>
            </select>
          </label>
          <label>Zoom
            <select data-world-storyline-zoom>
              <option value="1">1</option>
              <option value="2">2</option>
              <option value="3">3</option>
              <option value="4">4</option>
              <option value="5">5</option>
              <option value="6">6</option>
              <option value="7">7</option>
              <option value="8" selected>8</option>
              <option value="9">9</option>
              <option value="10">10</option>
              <option value="11">11</option>
              <option value="12">12</option>
              <option value="13">13</option>
              <option value="14">14</option>
              <option value="15">15</option>
              <option value="16">16</option>
            </select>
          </label>
          <div class="world-storyline-globe__actions" role="group" aria-label="Globe view controls">
            <button type="button" data-world-storyline-highest-density>Highest density</button>
            <button type="button" data-world-storyline-fullscreen>Fullscreen</button>
          </div>
        </div>'),
      ],
      'summary' => [
        '#markup' => '<div class="world-storyline-globe__summary" data-world-storyline-summary aria-live="polite">Loading canonical storyline locations…</div>',
      ],
      'coverage' => [
        '#markup' => '<section class="world-storyline-globe__coverage">
          <div data-world-storyline-coverage aria-live="polite">Loading H3 database coverage…</div>
          <p>Database-wide distinct cells across all worlds and levels. Represented cells include parents of finer stored cells; this measures cell presence, not complete terrain or surface-area coverage.</p>
          <div class="world-storyline-globe__coverage-table"><table data-world-storyline-coverage-table>
            <caption>Database coverage at the selected H3 resolution</caption>
            <thead><tr><th scope="col">Resolution</th><th scope="col">Globe cells</th><th scope="col">Stored cells</th><th scope="col">Represented cells</th><th scope="col">Cell coverage</th></tr></thead>
            <tbody></tbody>
          </table></div>
        </section>',
      ],
      'canvas' => [
        '#markup' => '<div class="world-storyline-globe__canvas" data-world-storyline-canvas aria-label="Interactive 3D globe showing storyline or placed-object density"></div>',
      ],
      'legend' => [
        '#markup' => '<div class="world-storyline-globe__legend" data-world-storyline-legend></div>',
      ],
      'details' => [
        '#markup' => '<aside class="world-storyline-globe__details" data-world-storyline-details aria-live="polite">
          <strong>Select a hex</strong>
          <span>Click any highlighted H3 cell to inspect its data.</span>
        </aside>',
      ],
      'hex_selector' => [
        '#markup' => '<div class="world-storyline-globe__hex-selector" data-world-storyline-hex-selector>
          <label for="world-storyline-hex-select">Navigate to hex</label>
          <div class="world-storyline-globe__actions">
            <select id="world-storyline-hex-select" data-world-storyline-hex-select>
              <option value="">Loading hexes…</option>
            </select>
            <button type="button" class="btn btn-secondary btn-sm" data-world-storyline-hex-go>Go to hex</button>
          </div>
        </div>',
      ],
      'hint' => [
        '#markup' => '<p class="world-storyline-globe__hint">Drag to rotate · scroll or select a zoom number · R8: climate regions · R10: storylines · R14: placed-object anchors · Use the hex selector to navigate directly.</p>',
      ],
    ];

    $build['world_gm_agent'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['gm-storyline-wizard__assistant-panel', 'gm-storyline-wizard__assistant-panel--primary', 'editor-gm-agent', 'mb-5'],
        'data-world-gm-agent' => '',
      ],
      'header' => [
        '#markup' => '<div class="gm-storyline-wizard__assistant-header">
          <div>
            <p class="gm-storyline-wizard__assistant-eyebrow">World tools</p>
            <h3 id="world-gm-title">Game Master Agent</h3>
            <p>Use the standard GM harness to inspect map state and route to the right editor toolset.</p>
          </div>
          <span class="editor-gm-agent__state" data-world-gm-state role="status" aria-live="polite">Idle</span>
        </div>',
      ],
      'prompts' => [
        '#markup' => '<div class="gm-storyline-wizard__assistant-prompts" aria-label="Suggested requests">
          <button type="button" class="btn btn-secondary btn-sm" data-editor-gm-prompt="list_attention_items">List attention items</button>
          <button type="button" class="btn btn-secondary btn-sm" data-editor-gm-prompt="summarize_editor_suite_status">Summarize editor suite status</button>
          <button type="button" class="btn btn-secondary btn-sm" data-editor-gm-prompt="route_to_editor {\"target\":\"world\"}">Route me to world editing tools</button>
        </div>',
      ],
      'conversation_title' => [
        '#markup' => '<h4 class="gm-storyline-wizard__assistant-log-title">GM conversation</h4>',
      ],
      'transcript' => [
        '#markup' => '<ol class="gm-storyline-wizard__assistant-log" data-world-gm-transcript aria-label="GM conversation" aria-live="polite" aria-relevant="additions"></ol>',
      ],
      'composer' => [
        '#markup' => '<form class="gm-storyline-wizard__assistant-composer" data-world-gm-form>
          <label for="world-gm-input">Ask the Game Master Agent</label>
          <textarea id="world-gm-input" class="form-textarea" rows="4" data-world-gm-input placeholder="Try: list_attention_items"></textarea>
          <div class="gm-storyline-wizard__assistant-composer-actions">
            <span>Enter to send · Shift + Enter for a new line</span>
            <button type="submit" class="btn btn-primary" data-world-gm-action="gm-send">Send to GM</button>
          </div>
        </form>',
      ],
      'disclosures' => [
        '#markup' => '<div class="editor-gm-agent__disclosures">
          <section aria-label="Grounded GM context">
            <button type="button" class="btn btn-secondary btn-sm"
                    data-world-gm-action="gm-toggle-context"
                    aria-expanded="false"
                    aria-controls="world-gm-context-body">What the GM sees</button>
            <div id="world-gm-context-body" class="room-editor__gm-context-body" data-world-gm-context hidden></div>
          </section>
          <section aria-label="Assistant toolset">
            <button type="button" class="btn btn-secondary btn-sm"
                    data-world-gm-action="gm-toggle-tools"
                    aria-expanded="false"
                    aria-controls="world-gm-tools-body">Toolset</button>
            <div id="world-gm-tools-body" class="room-editor__gm-tools-body" data-world-gm-tools hidden></div>
          </section>
        </div>',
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
    $build['#attached']['library'][] = 'dungeoncrawler_content/world-gm-agent';
    $build['world_gm_agent']['#weight'] = -20;
    $build['storyline_globe']['#weight'] = -10;
    $build['#attached']['drupalSettings']['dungeoncrawlerWorldStorylineGlobe'] = [
      'dataUrl' => Url::fromRoute('dungeoncrawler_content.world_storyline_density')->toString(),
      'explorerUrl' => Url::fromRoute('dungeoncrawler_content.storyline_explorer')->toString(),
      'districtEditorUrlTemplate' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.dungeon_editor_edit', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
      'worldManagementUrl' => Url::fromRoute('dungeoncrawler_content.world_management')->toString(),
      'districtReassignUrlTemplate' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.world_district_reassign', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
      'districtDeleteUrlTemplate' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.world_district_delete', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
      'districtRelocationPreviewUrl' => Url::fromRoute('dungeoncrawler_content.district_relocation_preview')->toString(),
      'districtJobInspectUrl' => Url::fromRoute('dungeoncrawler_content.world_district_job_inspect')->toString(),
      'districtJobRetryUrl' => Url::fromRoute('dungeoncrawler_content.world_district_job_retry')->toString(),
      'canManageDistricts' => $this->currentUser()->isAuthenticated() && $this->currentUser()->hasPermission('administer dungeoncrawler content'),
      'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
    ];
    $build['#attached']['drupalSettings']['dungeoncrawlerWorldGm'] = [
      'enabled' => $this->currentUser()->isAuthenticated(),
      'gmUrl' => Url::fromRoute('dungeoncrawler_content.editor_suite_gm_describe')->toString(),
      'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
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

    $stored_cells = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
      ->fields('h', ['h3_index', 'h3_resolution'])
      ->distinct()
      ->execute();
    $payload = $this->buildStorylineDensityPayload($storyline_rows, $district_rows);
    $payload['resolution_coverage'] = H3SpatialHelper::resolutionCoverageInventory(
      (static function () use ($stored_cells): \Generator {
        while (($row = $stored_cells->fetchAssoc()) !== FALSE) {
          yield $row;
        }
      })(),
    );
    $response = new JsonResponse($payload);
    $response->headers->set('Cache-Control', 'public, max-age=300');
    return $response;
  }

  /**
   * Reassign a district to a new R10 H3 cell.
   */
  public function reassignDistrict(string $dungeon_id, Request $request): JsonResponse {
    if (!($this->database instanceof Connection)) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_storage_unavailable',
          'message' => 'District storage is unavailable.',
        ],
      ], 503);
    }
    if (!$this->currentUser()->isAuthenticated() || !$this->currentUser()->hasPermission('administer dungeoncrawler content')) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_forbidden',
          'message' => 'You do not have permission to change district placement.',
        ],
      ], 403);
    }
    try {
      $body = json_decode((string) $request->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($body) || !is_string($body['target_h3_index'] ?? NULL)) {
        throw new \InvalidArgumentException('world_district_reassign_request_invalid');
      }
      $target = strtolower(trim($body['target_h3_index']));
      if (!preg_match('/^[0-9a-f]{1,16}$/', $target)
        || H3SpatialHelper::h3CellResolution($target) !== 10) {
        throw new \InvalidArgumentException('world_district_reassign_target_invalid');
      }
      $row = $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'dungeon_data', 'published_version_id'])
        ->condition('d.dungeon_id', $dungeon_id)
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \RuntimeException('world_district_not_found');
      }
      $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($payload)) {
        throw new \RuntimeException('world_district_payload_invalid');
      }
      $metadata = is_array($payload['metadata'] ?? NULL) ? $payload['metadata'] : [];
      if (($payload['kind'] ?? 'district') !== 'district') {
        throw new \RuntimeException('world_district_kind_invalid');
      }
      if (!$this->dungeonEditor instanceof DungeonEditorService) {
        throw new \RuntimeException('world_district_editor_service_unavailable');
      }
      $map_context = trim((string) ($metadata['map_context_id'] ?? ''));
      $world_id = trim((string) ($metadata['world_id'] ?? ''));
      $level_id = is_int($metadata['level_id'] ?? NULL) ? (int) $metadata['level_id'] : 0;
      $source_latitude = (float) ($metadata['h3_origin']['latitude'] ?? 0);
      $source_longitude = (float) ($metadata['h3_origin']['longitude'] ?? 0);
      $source = H3SpatialHelper::latLngToH3Index($source_latitude, $source_longitude, 10);
      if ($map_context === '' || $world_id === '') {
        throw new \DomainException('world_district_identity_invalid');
      }
      $preview = $this->dungeonEditor->districtRelocationPreview(
        $dungeon_id,
        $source,
        $map_context,
        $target,
      );
      if (!empty($preview['target_occupied'])) {
        throw new \DomainException('world_district_target_occupied');
      }
      $center = H3SpatialHelper::h3CellCenter($target);
      $metadata['h3_origin'] = [
        'latitude' => (float) $center['latitude'],
        'longitude' => (float) $center['longitude'],
      ];
      $draft = $this->dungeonEditor->createDraft($dungeon_id);
      $draft_id = trim((string) ($draft['draft_id'] ?? ''));
      $revision = (int) ($draft['revision'] ?? 0);
      if ($draft_id === '') {
        throw new \RuntimeException('world_district_move_draft_unavailable');
      }
      $uuid = \Drupal::service('uuid');
      $this->dungeonEditor->applyCommand($draft_id, [
        'command_id' => $uuid->generate(),
        'expected_revision' => $revision,
        'type' => 'set_dungeon_metadata',
        'payload' => ['changes' => ['metadata' => ['h3_origin' => $metadata['h3_origin']]]],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $updated = $this->dungeonEditor->getDraft($draft_id);
      $updated_revision = (int) ($updated['revision'] ?? $revision);
      $version = $this->nextDistrictPublicationVersion((string) ($row['published_version_id'] ?? ''));
      $this->dungeonEditor->publish(
        $draft_id,
        $updated_revision,
        (int) $this->currentUser()->id(),
        [
          'version' => $version,
          'publication_note' => 'Moved district H3 R10 origin through World map.',
          'expected_base_version_id' => (string) ($draft['base_version_id'] ?? ($row['published_version_id'] ?? '')),
        ],
      );
      return new JsonResponse([
        'data' => [
          'dungeon_id' => $dungeon_id,
          'target_h3_index' => $target,
          'origin' => $metadata['h3_origin'],
          'metadata_custom' => $this->nonSystemDistrictMetadata($metadata),
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_reassign_failed',
          'message' => $exception->getMessage(),
        ],
      ], 400);
    }
  }

  /**
   * Deletes a district from the canonical district table.
   */
  public function deleteDistrict(string $dungeon_id): JsonResponse {
    if (!($this->database instanceof Connection)) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_storage_unavailable',
          'message' => 'District storage is unavailable.',
        ],
      ], 503);
    }
    if (!$this->currentUser()->isAuthenticated() || !$this->currentUser()->hasPermission('administer dungeoncrawler content')) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_forbidden',
          'message' => 'You do not have permission to delete districts.',
        ],
      ], 403);
    }
    try {
      $transaction = $this->database->startTransaction();
      $deleted = $this->database->delete('dungeoncrawler_content_dungeons')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
      if ($deleted < 1) {
        throw new \RuntimeException('world_district_not_found');
      }
      $this->database->delete('dungeoncrawler_content_h3_room_cells')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
      $this->database->delete('dungeoncrawler_content_h3_room_anchors')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
      $this->database->delete('dungeoncrawler_content_dungeon_editor_drafts')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
      unset($transaction);
      return new JsonResponse(['data' => ['dungeon_id' => $dungeon_id, 'deleted' => TRUE]]);
    }
    catch (\Throwable $exception) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_delete_failed',
          'message' => $exception->getMessage(),
        ],
      ], 400);
    }
  }

  /**
   * Reads district job readiness and the stored generation receipt summary.
   */
  public function inspectDistrictJob(Request $request): JsonResponse {
    if (!($this->database instanceof Connection)
      || !($this->districtJobRecovery instanceof DistrictJobRecoveryQueryService)
      || !($this->districtReceiptRepository instanceof DistrictGenerationReceiptRepository)) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_storage_unavailable',
          'message' => 'District job readiness storage is unavailable.',
        ],
      ], 503);
    }
    if (!$this->canManageDistrictRecovery()) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_forbidden',
          'message' => 'You do not have permission to inspect district jobs.',
        ],
      ], 403);
    }
    try {
      $identity = $this->normalizeDistrictJobInput($request->query->all(), 'world_district_job_inspect_request_invalid');
      return new JsonResponse(['data' => $this->inspectDistrictJobIdentity($identity)]);
    }
    catch (\Throwable $exception) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_inspect_failed',
          'message' => $exception->getMessage(),
        ],
      ], 400);
    }
  }

  /**
   * Retries failed district and/or elevation jobs through existing adapters.
   */
  public function retryDistrictJob(Request $request): JsonResponse {
    if (!($this->database instanceof Connection)
      || !($this->districtJobRecovery instanceof DistrictJobRecoveryQueryService)
      || !($this->districtJobLedger instanceof DistrictJobLedger)
      || !($this->elevationJobLedger instanceof ElevationJobLedger)) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_storage_unavailable',
          'message' => 'District job recovery storage is unavailable.',
        ],
      ], 503);
    }
    if (!$this->canManageDistrictRecovery()) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_forbidden',
          'message' => 'You do not have permission to retry district jobs.',
        ],
      ], 403);
    }
    try {
      $body = json_decode((string) $request->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($body)) {
        throw new \InvalidArgumentException('world_district_job_retry_request_invalid');
      }
      $identity = $this->normalizeDistrictJobInput($body, 'world_district_job_retry_request_invalid');
      $scope = NULL;
      if (array_key_exists('scope', $body) && $body['scope'] !== NULL) {
        if (!is_string($body['scope']) || !in_array($body['scope'], ['district', 'elevation', 'failed'], TRUE)) {
          throw new \InvalidArgumentException('district_job_recovery_scope_invalid');
        }
        $scope = $body['scope'];
      }
      return new JsonResponse(['data' => $this->retryFailedDistrictJobIdentity($identity, $scope)]);
    }
    catch (\Throwable $exception) {
      return new JsonResponse([
        'error' => [
          'code' => 'world_district_job_retry_failed',
          'message' => $exception->getMessage(),
        ],
      ], 400);
    }
  }

  /**
   * Checks permission for district job recovery affordances.
   */
  protected function canManageDistrictRecovery(): bool {
    return $this->currentUser()->isAuthenticated()
      && $this->currentUser()->hasPermission('administer dungeoncrawler content');
  }

  /**
   * Normalizes a district job identity from query or JSON input.
   *
   * @return array{campaign_id:int,world_id:string,level_id:int,h3_r10:string}
   *   Normalized identity.
   */
  protected function normalizeDistrictJobInput(array $source, string $error_code): array {
    $campaign_id = $this->parseDistrictJobInteger($source['campaign_id'] ?? NULL);
    $level_id = $this->parseDistrictJobInteger($source['level_id'] ?? NULL);
    $world_id = is_string($source['world_id'] ?? NULL) ? trim($source['world_id']) : '';
    $h3_r10 = is_string($source['h3_r10'] ?? NULL) ? strtolower(trim($source['h3_r10'])) : '';
    if ($campaign_id === NULL || $campaign_id < 1
      || $level_id === NULL
      || $level_id < DistrictJobLedger::MIN_LEVEL_ID
      || $level_id > DistrictJobLedger::MAX_LEVEL_ID
      || $world_id === '' || strlen($world_id) > 128 || !mb_check_encoding($world_id, 'UTF-8')
      || !preg_match('/^[0-9a-f]{15}$/D', $h3_r10)
      || H3SpatialHelper::h3CellResolution($h3_r10) !== 10) {
      throw new \InvalidArgumentException($error_code);
    }
    return [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'h3_r10' => $h3_r10,
    ];
  }

  /**
   * Parses an integer accepted from a query string or JSON body.
   */
  private function parseDistrictJobInteger(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (!is_string($value) || !preg_match('/^-?[0-9]{1,18}$/D', $value)) {
      return NULL;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    return $parsed === FALSE ? NULL : $parsed;
  }

  /**
   * Builds the read-only district job inspection payload.
   *
   * @param array{campaign_id:int,world_id:string,level_id:int,h3_r10:string} $identity
   *   Normalized district job identity.
   *
   * @return array<string, mixed>
   *   Readiness projection and stored receipt summary.
   */
  protected function inspectDistrictJobIdentity(array $identity): array {
    $recovery = $this->districtJobRecovery;
    $receipts = $this->districtReceiptRepository;
    if (!$recovery instanceof DistrictJobRecoveryQueryService
      || !$receipts instanceof DistrictGenerationReceiptRepository) {
      throw new \RuntimeException('world_district_job_storage_unavailable');
    }
    return [
      'identity' => $identity,
      'readiness' => $recovery->readiness(
        $identity['campaign_id'],
        $identity['world_id'],
        $identity['level_id'],
        $identity['h3_r10'],
      ),
      'receipt' => $receipts->load(
        (string) $identity['campaign_id'],
        $identity['world_id'],
        $identity['level_id'],
        $identity['h3_r10'],
      ),
    ];
  }

  /**
   * Retries failed jobs using only their immutable stored requests.
   *
   * @param array{campaign_id:int,world_id:string,level_id:int,h3_r10:string} $identity
   *   Normalized district job identity.
   * @param string|null $scope
   *   Optional district, elevation, or failed (all retryable) scope.
   *
   * @return array<string, mixed>
   *   Retried scopes and refreshed readiness projection.
   */
  protected function retryFailedDistrictJobIdentity(array $identity, ?string $scope = NULL): array {
    $recovery = $this->districtJobRecovery;
    if (!$recovery instanceof DistrictJobRecoveryQueryService
      || !$this->districtJobLedger instanceof DistrictJobLedger
      || !$this->elevationJobLedger instanceof ElevationJobLedger) {
      throw new \RuntimeException('world_district_job_storage_unavailable');
    }
    $readiness = $recovery->readiness(
      $identity['campaign_id'],
      $identity['world_id'],
      $identity['level_id'],
      $identity['h3_r10'],
    );
    $scopes = [];
    if ($scope === NULL || $scope === 'failed') {
      foreach ([
        DistrictJobRecoveryQueryService::SCOPE_DISTRICT => $readiness['district_job']['retryable'] ?? FALSE,
        DistrictJobRecoveryQueryService::SCOPE_ELEVATION => $readiness['elevation_job']['retryable'] ?? FALSE,
      ] as $candidate => $retryable) {
        if ($retryable) {
          $scopes[] = $candidate;
        }
      }
    }
    elseif (in_array($scope, DistrictJobRecoveryQueryService::SCOPES, TRUE)) {
      $scopes[] = $scope;
    }
    if ($scopes === []) {
      throw new \RuntimeException('district_job_retry_requires_failed_status');
    }

    $requests = [];
    foreach ($scopes as $candidate) {
      $row = $candidate === DistrictJobRecoveryQueryService::SCOPE_DISTRICT
        ? $this->districtJobLedger->status($identity['campaign_id'], $identity['world_id'], $identity['level_id'], $identity['h3_r10'])
        : $this->elevationJobLedger->status($identity['campaign_id'], $identity['world_id'], $identity['level_id'], $identity['h3_r10']);
      $prefix = $candidate === DistrictJobRecoveryQueryService::SCOPE_DISTRICT ? 'district_job' : 'elevation_job';
      if ($row === NULL) {
        throw new \RuntimeException($prefix . '_missing');
      }
      if (($row['status'] ?? NULL) !== 'failed') {
        throw new \RuntimeException($prefix . '_retry_requires_failed_status');
      }
      try {
        $request = json_decode((string) ($row['request_json'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        throw new \RuntimeException($prefix . '_stored_request_invalid', 0, $exception);
      }
      if (!is_array($request) || $request === [] || array_is_list($request)) {
        throw new \RuntimeException($prefix . '_stored_request_invalid');
      }
      $requests[$candidate] = $request;
    }

    $retried = [];
    foreach ($requests as $candidate => $request) {
      if ($candidate === DistrictJobRecoveryQueryService::SCOPE_DISTRICT
        && ($request['source_kind'] ?? NULL) === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE) {
        if (!$this->forestCaveDistrictQueue instanceof ForestCaveDistrictQueue) {
          throw new \RuntimeException('forest_cave_district_queue_unavailable');
        }
        $retried_job = $this->forestCaveDistrictQueue->retryFailed(
          (int) ($request['campaign_id'] ?? 0),
          (string) ($request['world_id'] ?? ''),
          (int) ($request['level_id'] ?? 0),
          (string) ($request['h3_r10'] ?? ($request['district_h3'] ?? '')),
        );
      }
      else {
        $retried_job = $recovery->retryFailed($candidate, $request);
      }
      if ($retried_job) {
        $retried[] = $candidate;
      }
    }
    return [
      'identity' => $identity,
      'retried' => $retried,
      'readiness' => $recovery->readiness(
        $identity['campaign_id'],
        $identity['world_id'],
        $identity['level_id'],
        $identity['h3_r10'],
      ),
    ];
  }

  /**
   * Aggregate region, storyline, and placed-object density layers.
   */
  protected function buildStorylineDensityPayload(array $storyline_rows, array $district_rows): array {
    $district_readiness = $this->buildDistrictReadinessPayload($this->loadDistrictJobReadinessRows());
    $readiness_by_cell = [];
    foreach ($district_readiness['entries'] as $entry) {
      $readiness_by_cell[$entry['world_id'] . '|' . $entry['level_id'] . '|' . $entry['h3_r10']] = $entry;
    }
    $readiness_by_district = [];
    $districts = [];
    $unlocated_object_count = 0;
    foreach ($district_rows as $row) {
      $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE);
      $metadata = is_array($payload['metadata'] ?? NULL) ? $payload['metadata'] : [];
      $origin = is_array($metadata['h3_origin'] ?? NULL) ? $metadata['h3_origin'] : [];
      $dungeon_id = trim((string) ($row['dungeon_id'] ?? ''));
      if ($dungeon_id === ''
        || !is_numeric($origin['latitude'] ?? NULL)
        || !is_numeric($origin['longitude'] ?? NULL)) {
        $unlocated_object_count += count(array_unique(array_column(
          (array) ($metadata['compiled_surface']['placements'] ?? []), 'instance_id',
        )));
        continue;
      }
      $districts[$dungeon_id] = [
        'dungeon_id' => $dungeon_id,
        'name' => (string) ($payload['name'] ?? ''),
        'latitude' => (float) $origin['latitude'],
        'longitude' => (float) $origin['longitude'],
        'metadata_custom' => $this->nonSystemDistrictMetadata($metadata),
        'map_context_id' => trim((string) ($metadata['map_context_id'] ?? '')),
        'world_id' => trim((string) ($metadata['world_id'] ?? '')),
        'level_id' => (int) ($metadata['level_id'] ?? 0),
        'placements' => (array) ($metadata['compiled_surface']['placements'] ?? []),
      ];
    }

    $district_markers = [];
    foreach ($districts as $district) {
      $indexes = [];
      foreach (self::WORLD_HEATMAP_RESOLUTIONS as $resolution) {
        $indexes[$resolution] = H3SpatialHelper::latLngToH3Index(
          $district['latitude'],
          $district['longitude'],
          $resolution,
        );
      }
      $world_id = $district['world_id'] !== '' ? $district['world_id'] : 'default';
      $h3_r10 = strtolower((string) ($indexes[10] ?? ''));
      $readiness = $readiness_by_cell[$world_id . '|' . $district['level_id'] . '|' . $h3_r10] ?? NULL;
      $readiness_by_district[$district['dungeon_id']] = $readiness;
      $district_markers[] = [
        'dungeon_id' => $district['dungeon_id'],
        'name' => $district['name'] !== '' ? $district['name'] : $district['dungeon_id'],
        'family' => 'District',
        'world_id' => $world_id,
        'level_id' => $district['level_id'],
        'map_context_id' => $district['map_context_id'],
        'metadata_custom' => $district['metadata_custom'],
        'latitude' => $district['latitude'],
        'longitude' => $district['longitude'],
        'h3_indexes' => $indexes,
        'h3_r10' => $h3_r10,
        'readiness' => $readiness,
      ];
    }

    $aggregates = array_fill_keys(self::WORLD_HEATMAP_RESOLUTIONS, []);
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
        foreach ([10, 14] as $resolution) {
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

    foreach ($this->loadResolution8RegionRows() as $row) {
      $cell = strtolower(trim((string) ($row['h3_index_h8'] ?? '')));
      if ($cell === '') {
        continue;
      }
      $entry = &$aggregates[8][$cell];
      $entry ??= [
        'h3_index' => $cell,
        'resolution' => 8,
        'storylines' => [],
        'storylines_by_level' => [],
        'storylines_by_world_level' => [],
        'districts' => [],
        'districts_by_level' => [],
        'districts_by_world_level' => [],
        'regions' => [],
        'world_ids' => [],
        'level_ids' => [],
      ];
      $region_code = trim((string) ($row['region_code'] ?? ''));
      if ($region_code === '') {
        continue;
      }
      $region_name = trim((string) ($row['region_name'] ?? ''));
      if ($region_name === '') {
        $region_name = $region_code;
      }
      $environment_type = trim((string) ($row['environment_type'] ?? ''));
      $entry['regions'][$region_code] = [
        'source_dataset' => (string) ($row['source_dataset'] ?? ''),
        'source_resolution' => (string) ($row['source_resolution'] ?? ''),
        'source_priority' => (int) ($row['source_priority'] ?? 0),
        'region_code' => $region_code,
        'region_name' => $region_name,
        'biome_name' => (string) ($row['biome_name'] ?? ''),
        'realm_name' => (string) ($row['realm_name'] ?? ''),
        'environment_type' => $environment_type !== '' ? $environment_type : $region_name,
        'color_rgb' => (string) ($row['color_rgb'] ?? ''),
      ];
      unset($entry);
    }

    $world_object_counts = [];
    foreach ($districts as $district) {
      $world = $district['world_id'] !== '' ? $district['world_id'] : 'default';
      $level = (string) $district['level_id'];
      $world_level_storyline_ids[$world][$level] ??= [];
      $world_object_counts[$world][$level] ??= 0;
      $seen = [];
      foreach ($district['placements'] as $placement) {
        if (!is_array($placement) || !is_string($placement['instance_id'] ?? NULL)
          || trim($placement['instance_id']) === ''
          || !is_int($placement['anchor_hex']['q'] ?? NULL)
          || !is_int($placement['anchor_hex']['r'] ?? NULL)
          || !is_string($placement['definition_ref']['family'] ?? NULL)
          || trim($placement['definition_ref']['family']) === '') {
          throw new \RuntimeException('world_object_heatmap_placement_invalid:' . $district['dungeon_id']);
        }
        if (isset($seen[$placement['instance_id']])) {
          continue;
        }
        $seen[$placement['instance_id']] = TRUE;
        $cell = H3SpatialHelper::projectDungeonLevelCell(
          $district['dungeon_id'],
          $placement['anchor_hex']['q'],
          $placement['anchor_hex']['r'],
          'district',
          ['latitude' => $district['latitude'], 'longitude' => $district['longitude']],
        )['h3_index'];
        $entry = &$aggregates[14][$cell];
        $entry ??= [
          'h3_index' => $cell,
          'resolution' => 14,
          'storylines' => [],
          'storylines_by_level' => [],
          'storylines_by_world_level' => [],
          'districts' => [],
          'districts_by_level' => [],
          'districts_by_world_level' => [],
          'world_ids' => [],
          'level_ids' => [],
        ];
        $family = $placement['definition_ref']['family'];
        $entry['objects_by_world_level'][$world][$level][$family] =
          ($entry['objects_by_world_level'][$world][$level][$family] ?? 0) + 1;
        $world_object_counts[$world][$level]++;
        unset($entry);
      }
    }

    $resolutions = [];
    $all_storyline_ids = array_fill_keys(array_values(array_filter(array_map(
      static fn(array $row): string => trim((string) ($row['template_id'] ?? '')),
      $storyline_rows,
    ))), TRUE);
    foreach ($aggregates as $resolution => $entries) {
      $occupied_cells = array_keys($entries);
      $context_radius = $resolution === 8 ? 2 : ($resolution === 10 ? 2 : 1);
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
        $boundary = array_map(
          static function (array $vertex): array {
            return [
              rad2deg($vertex['longitude_radians']),
              rad2deg($vertex['latitude_radians']),
            ];
          },
          H3SpatialHelper::h3CellBoundary($entry['h3_index']),
        );
        if ($boundary !== []) {
          $boundary[] = $boundary[0];
        }
        $storylines = array_values($entry['storylines']);
        $regions = array_values($entry['regions'] ?? []);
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
          array_keys($entry['objects_by_world_level'] ?? []),
        )));
        sort($world_keys, SORT_STRING);
        foreach ($world_keys as $world_key) {
          $world_levels = [];
          $world_level_keys = array_values(array_unique(array_merge(
            array_keys($entry['storylines_by_world_level'][$world_key] ?? []),
            array_keys($entry['districts_by_world_level'][$world_key] ?? []),
            array_keys($entry['objects_by_world_level'][$world_key] ?? []),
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
              'object_count' => array_sum($entry['objects_by_world_level'][$world_key][$world_level_key] ?? []),
              'object_families' => $entry['objects_by_world_level'][$world_key][$world_level_key] ?? [],
            ];
          }
          $worlds[$world_key] = $world_levels;
        }
        usort($storylines, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        usort($regions, static fn(array $a, array $b): int => strcmp($a['region_code'], $b['region_code']));
        usort($district_list, static fn(array $a, array $b): int => strcmp($a['dungeon_id'], $b['dungeon_id']));
        $count = $resolution === 8 ? count($regions) : count($storylines);
        $features[] = [
          'type' => 'Feature',
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [$boundary],
          ],
          'properties' => [
            'h3_index' => $entry['h3_index'],
            'resolution' => $entry['resolution'],
            'count' => $count,
            'district_count' => count($district_list),
            'center' => $center,
            'storylines' => $storylines,
            'regions' => $regions,
            'region_count' => count($regions),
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

    $region_count = 0;
    if (isset($resolutions['8']['features'])) {
      $all_regions = [];
      foreach ($resolutions['8']['features'] as $feature) {
        foreach ((array) ($feature['properties']['regions'] ?? []) as $region) {
          $all_regions[(string) ($region['source_dataset'] ?? '') . ':' . (string) ($region['region_code'] ?? '')] = TRUE;
        }
      }
      $region_count = count($all_regions);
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
      'world_object_counts' => $world_object_counts,
      'unlocated_object_count' => $unlocated_object_count,
      'minimum_resolution' => 8,
      'maximum_resolution' => 14,
      'storyline_count' => count($storyline_rows),
      'region_count' => $region_count,
      'district_count' => count($districts),
      'district_index' => array_map(static fn(array $district): array => [
        'dungeon_id' => $district['dungeon_id'],
        'name' => $district['name'],
        'map_context_id' => $district['map_context_id'],
        'world_id' => $district['world_id'],
        'level_id' => $district['level_id'],
        'latitude' => $district['latitude'],
        'longitude' => $district['longitude'],
        'metadata_custom' => $district['metadata_custom'],
        'h3_r10' => strtolower((string) H3SpatialHelper::latLngToH3Index((float) $district['latitude'], (float) $district['longitude'], 10)),
        'readiness' => $readiness_by_district[$district['dungeon_id']] ?? NULL,
      ], $districts),
      'district_markers' => $district_markers,
      'district_readiness' => $district_readiness,
      'available_worlds' => $available_worlds,
      'default_world' => $default_world,
      'world_levels' => $world_levels,
      'default_level' => in_array(0, $default_levels, TRUE) ? 0 : ($default_levels[0] ?? 0),
      'world_storyline_counts' => $world_storyline_counts,
      'resolutions' => $resolutions,
    ];
  }

  /**
   * Builds the read-only district generation readiness projection.
   *
   * @param array<int, array<string, mixed>> $job_rows
   *   District job rows keyed by campaign identity. Multiple campaign rows for
   *   one world/level/H3 cell are collapsed with the most urgent status first.
   *
   * @return array<string, mixed>
   *   Status labels, per-status cell counts, and normalized readiness entries.
   */
  protected function buildDistrictReadinessPayload(array $job_rows): array {
    $grouped = [];
    foreach ($job_rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $entry = $this->normalizeDistrictReadinessRow($row);
      if ($entry === NULL) {
        continue;
      }
      $key = $entry['world_id'] . '|' . $entry['level_id'] . '|' . $entry['h3_r10'];
      $grouped[$key][$entry['campaign_id']] = $entry;
    }

    $entries = [];
    $counts = array_fill_keys(self::DISTRICT_READINESS_STATUSES, 0);
    foreach ($grouped as $campaign_rows) {
      $campaigns = array_values($campaign_rows);
      usort($campaigns, static function (array $a, array $b): int {
        $priority = (self::DISTRICT_READINESS_PRIORITY[$b['status']] ?? 0)
          <=> (self::DISTRICT_READINESS_PRIORITY[$a['status']] ?? 0);
        if ($priority !== 0) {
          return $priority;
        }
        $updated = (int) ($b['updated'] ?? 0) <=> (int) ($a['updated'] ?? 0);
        if ($updated !== 0) {
          return $updated;
        }
        return strcmp((string) $a['campaign_id'], (string) $b['campaign_id']);
      });
      $primary = $campaigns[0];
      $counts[$primary['status']] = ($counts[$primary['status']] ?? 0) + 1;
      $entries[] = [
        'campaign_id' => $primary['campaign_id'],
        'world_id' => $primary['world_id'],
        'level_id' => $primary['level_id'],
        'h3_r10' => $primary['h3_r10'],
        'status' => $primary['status'],
        'job_status' => $primary['job_status'],
        'readiness_status' => $primary['readiness_status'],
        'ready' => $primary['ready'],
        'retryable' => $primary['retryable'],
        'receipt_ref' => $primary['receipt_ref'],
        'attempts' => $primary['attempts'],
        'last_error' => $primary['last_error'],
        'updated' => $primary['updated'],
        'job_count' => count($campaigns),
        'campaigns' => array_map(static fn(array $campaign): array => [
          'campaign_id' => $campaign['campaign_id'],
          'status' => $campaign['status'],
          'job_status' => $campaign['job_status'],
          'readiness_status' => $campaign['readiness_status'],
          'ready' => $campaign['ready'],
          'retryable' => $campaign['retryable'],
          'receipt_ref' => $campaign['receipt_ref'],
          'attempts' => $campaign['attempts'],
          'last_error' => $campaign['last_error'],
          'updated' => $campaign['updated'],
        ], $campaigns),
      ];
    }
    usort($entries, static function (array $a, array $b): int {
      return strcmp($a['world_id'], $b['world_id'])
        ?: ($a['level_id'] <=> $b['level_id'])
        ?: strcmp($a['h3_r10'], $b['h3_r10'])
        ?: strcmp((string) $a['campaign_id'], (string) $b['campaign_id']);
    });

    return [
      'statuses' => self::DISTRICT_READINESS_STATUSES,
      'status_labels' => [
        'pending' => 'Pending',
        'running' => 'Running',
        'ready' => 'Ready',
        'failed' => 'Failed',
        'blocked' => 'Blocked',
      ],
      'counts' => $counts,
      'entries' => $entries,
    ];
  }

  /**
   * Normalizes one district job row for read-only readiness presentation.
   *
   * @param array<string, mixed> $row
   *   Raw district job row.
   *
   * @return array<string, mixed>|null
   *   Normalized row, or NULL when required identity fields are missing.
   */
  private function normalizeDistrictReadinessRow(array $row): ?array {
    $world_id = trim((string) ($row['world_id'] ?? ''));
    $h3_r10 = strtolower(trim((string) ($row['h3_r10'] ?? '')));
    $campaign_id = $row['campaign_id'] ?? NULL;
    $level_id = $row['level_id'] ?? NULL;
    if ($world_id === '' || $h3_r10 === '' || !is_numeric($campaign_id) || !is_numeric($level_id)) {
      return NULL;
    }
    $job_status = strtolower(trim((string) ($row['status'] ?? '')));
    if (!in_array($job_status, ['pending', 'running', 'ready', 'failed'], TRUE)) {
      $job_status = 'pending';
    }
    $readiness_status = strtolower(trim((string) ($row['readiness_status'] ?? '')));
    if (!in_array($readiness_status, ['pending', 'blocked', 'ready', 'failed'], TRUE)) {
      $readiness_status = 'pending';
    }
    if ($job_status === 'failed' || $readiness_status === 'failed') {
      $status = 'failed';
    }
    elseif ($job_status === 'running') {
      $status = 'running';
    }
    elseif ($readiness_status === 'blocked') {
      $status = 'blocked';
    }
    elseif ($job_status === 'ready' && $readiness_status === 'ready') {
      $status = 'ready';
    }
    else {
      $status = 'pending';
    }
    $receipt_ref = trim((string) ($row['receipt_ref'] ?? ''));
    $last_error = trim((string) ($row['last_error'] ?? ''));
    $updated = $row['updated'] ?? NULL;
    $attempts = $row['attempts'] ?? 0;
    return [
      'campaign_id' => (string) ((int) $campaign_id),
      'world_id' => $world_id,
      'level_id' => (int) $level_id,
      'h3_r10' => $h3_r10,
      'status' => $status,
      'job_status' => $job_status,
      'readiness_status' => $readiness_status,
      'ready' => $status === 'ready',
      'retryable' => $status === 'failed',
      'receipt_ref' => $receipt_ref !== '' ? $receipt_ref : NULL,
      'attempts' => is_numeric($attempts) ? max(0, (int) $attempts) : 0,
      'last_error' => $last_error !== '' ? $last_error : NULL,
      'updated' => is_numeric($updated) ? (int) $updated : NULL,
    ];
  }

  /**
   * Loads read-only district job rows for the world-map readiness projection.
   *
   * @return array<int, array<string, mixed>>
   *   Read-only district job rows.
   */
  protected function loadDistrictJobReadinessRows(): array {
    if (!$this->database instanceof Connection
      || !$this->database->schema()->tableExists('dungeoncrawler_content_district_jobs')) {
      return [];
    }
    return $this->database->select('dungeoncrawler_content_district_jobs', 'j')
      ->fields('j', [
        'campaign_id',
        'world_id',
        'level_id',
        'h3_r10',
        'status',
        'readiness_status',
        'receipt_ref',
        'last_error',
        'attempts',
        'updated',
      ])
      ->orderBy('world_id')
      ->orderBy('level_id')
      ->orderBy('h3_r10')
      ->orderBy('campaign_id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Loads resolved h8 region rows for world-map resolution 8.
   *
   * @return array<int, array<string, mixed>>
   *   Resolved region rows keyed by canonical H8 index.
   */
  protected function loadResolution8RegionRows(): array {
    return (new GeographicRegionResolver($this->database))->resolveH8Regions();
  }

  /**
   * Returns district metadata that is safe and useful for world-map editors.
   */
  private function nonSystemDistrictMetadata(array $metadata): array {
    $system_keys = [
      'h3_origin' => TRUE,
      'world_id' => TRUE,
      'level_id' => TRUE,
      'map_context_id' => TRUE,
      'compiled_surface' => TRUE,
      'provenance' => TRUE,
    ];
    $result = [];
    foreach ($metadata as $key => $value) {
      if (!is_string($key) || isset($system_keys[$key])) {
        continue;
      }
      $result[$key] = $value;
    }
    return $result;
  }

  /**
   * Returns the next publication version for a world-map district move.
   */
  private function nextDistrictPublicationVersion(string $published_version_id): string {
    $version = '';
    if ($published_version_id !== '') {
      $version = (string) ($this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
        ->fields('v', ['version'])
        ->condition('version_id', $published_version_id)
        ->range(0, 1)
        ->execute()
        ->fetchField() ?: '');
    }
    if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $match)) {
      return sprintf('%d.%d.%d', (int) $match[1], (int) $match[2], (int) $match[3] + 1);
    }
    return '1.0.1';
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
