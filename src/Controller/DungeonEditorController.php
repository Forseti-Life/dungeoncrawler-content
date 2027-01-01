<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGroundProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\SiteGenerationProfileRegistry;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Canonical Dungeon Editor page and JSON API.
 *
 * Mirrors RoomEditorController: permission gate, initial read model, and the
 * URL map the shell needs. All domain logic lives in DungeonEditorService.
 */
class DungeonEditorController extends ControllerBase {

  private const DRAFT_PLACEHOLDER = '00000000-0000-4000-8000-000000000000';

  public function __construct(
    protected DungeonEditorService $dungeonEditor,
    protected CsrfTokenGenerator $csrfToken,
    protected CacheBackendInterface $loadProgressCache,
    protected ?DistrictInstantiationService $districtInstantiation = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.dungeon_editor'),
      $container->get('csrf_token'),
      $container->get('cache.default'),
      $container->has('dungeoncrawler_content.district_instantiation')
        ? $container->get('dungeoncrawler_content.district_instantiation')
        : NULL,
    );
  }

  /**
   * Renders the editor shell.
   */
  public function page(Request $request, ?string $dungeon_id = NULL): array {
    $dungeons = array_map(
      static fn(array $dungeon): array => array_intersect_key(
        $dungeon,
        array_flip([
          'dungeon_id',
          'name',
          'publication_status',
          'published_version_id',
          'published_version',
          'has_active_draft',
        ])
      ),
      $this->dungeonEditor->listDungeons()
    );
    $back_url = Url::fromRoute('dungeoncrawler_content.dungeon_management')->toString();
    $back_label = 'Back to Dungeon Manager';
    $selected_storyline_draft_id = trim((string) $request->query->get('storyline_draft_id', ''));
    $placement_item_id = trim((string) $request->query->get('item_id', ''));
    $placement_mode = trim((string) $request->query->get('placement_mode', ''));
    $active_storyline_draft_id = $selected_storyline_draft_id;
    $active_storyline_draft_editable = FALSE;
    if ($selected_storyline_draft_id !== '') {
      if ($placement_item_id !== '') {
        $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_item_editor', [
          'definition_id' => $placement_item_id,
        ], [
          'query' => [
            'draft_id' => $selected_storyline_draft_id,
            'storyline_draft_id' => $selected_storyline_draft_id,
          ],
        ])->toString();
        $back_label = 'Back to Storyline Item Editor';
      }
      else {
        $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
          'query' => ['draft_id' => $selected_storyline_draft_id],
        ])->toString();
        $back_label = 'Back to Storyline Editor';
      }
    }
    if ($dungeon_id !== NULL) {
      $storylines = $this->dungeonEditor->storylineParents($dungeon_id);
      $requested = $selected_storyline_draft_id;
      $parent = $requested !== ''
        ? array_values(array_filter($storylines, static fn(array $story): bool => (string) ($story['draft_id'] ?? '') === $requested))
        : [];
      if ($parent === []) {
        $editing = array_values(array_filter($storylines, static fn(array $story): bool => (string) ($story['status'] ?? '') === 'editing'));
        $parent = $editing !== [] ? [$editing[0]] : ($storylines !== [] ? [$storylines[0]] : []);
      }
      if (count($parent) === 1) {
        $active_storyline_draft_id = (string) $parent[0]['draft_id'];
        $active_storyline_draft_editable = (string) ($parent[0]['status'] ?? '') === 'editing';
        if ($placement_item_id !== '') {
          $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_item_editor', [
            'definition_id' => $placement_item_id,
          ], [
            'query' => [
              'draft_id' => (string) $parent[0]['draft_id'],
              'storyline_draft_id' => (string) $parent[0]['draft_id'],
            ],
          ])->toString();
          $back_label = 'Back to Storyline Item Editor';
        }
        else {
          $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
            'query' => ['draft_id' => (string) $parent[0]['draft_id']],
          ])->toString();
          $back_label = 'Back to Storyline Editor';
        }
      }
    }
    if ($request->query->get('return_to') === 'world' && $selected_storyline_draft_id === '') {
      $back_url = Url::fromRoute('dungeoncrawler_content.world_management', [], [
        'query' => [
          'cell' => (string) $request->query->get('world_cell', ''),
          'context' => (string) $request->query->get('world_context', ''),
          'storyline_draft_id' => (string) $request->query->get('storyline_draft_id', ''),
          'storyline_template_id' => (string) $request->query->get('storyline_template_id', ''),
        ],
      ])->toString();
      $back_label = 'Back to World Editor';
    }
    $storyline_items = $active_storyline_draft_id !== ''
      ? $this->dungeonEditor->storylineItemPlacementCatalog($active_storyline_draft_id)
      : ['draft_id' => '', 'revision' => 0, 'items' => []];
    $storyline_actors = $active_storyline_draft_id !== ''
      ? $this->dungeonEditor->storylineActorPlacementCatalog($active_storyline_draft_id)
      : ['draft_id' => '', 'revision' => 0, 'actors' => []];
    return [
      '#theme' => 'dungeon_editor',
      // Carries a session-bound CSRF token, so it must never be cached.
      '#cache' => ['max-age' => 0],
      '#dungeons' => $dungeons,
      '#selected_dungeon_id' => $dungeon_id,
      '#district_ground_profiles' => DistrictGroundProfileRegistry::profiles(),
      '#generation_profiles' => SiteGenerationProfileRegistry::profiles(),
      '#story_scoped' => $active_storyline_draft_id !== '',
      '#back_url' => $back_url,
      '#back_label' => $back_label,
      '#placement_item_id' => $placement_item_id,
      '#placement_mode' => $placement_mode,
      '#attached' => [
        'library' => ['dungeoncrawler_content/dungeon-editor'],
        'drupalSettings' => [
          'dungeoncrawlerContent' => [
            'dungeonEditor' => [
              'dungeons' => $dungeons,
              'selectedDungeonId' => $dungeon_id,
              'selectedStorylineDraftId' => $active_storyline_draft_id,
              'selectedStorylineDraftEditable' => $active_storyline_draft_editable,
              'storylineItems' => $storyline_items,
              'storylineActors' => $storyline_actors,
              'placementItemId' => $placement_item_id,
              'placementMode' => $placement_mode,
              'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
              'urls' => [
                'create' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_draft_create')->toString(),
                'open' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.dungeon_editor_open', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
                'draft' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_get'),
                'describe' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_describe'),
                'districtContext' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_district_context'),
                'loadProgress' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_rooms')->toString(),
                'rooms' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_rooms')->toString(),
                'command' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_command'),
                'simulate' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_simulate'),
                'validate' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_validate'),
                'warningDecision' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_warning_decision'),
                'publishReadiness' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_publish_readiness'),
                'publish' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_publish'),
                'placeImage' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_place_image'),
                'objectImage' => str_replace(
                  ['dungeon', 'placeholder-image-object'],
                  ['{kind}', '{object_id}'],
                  Url::fromRoute('dungeoncrawler_content.object_image', [
                    'kind' => 'dungeon',
                    'object_id' => 'placeholder-image-object',
                  ])->toString(),
                ),
                'gm' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_gm_describe'),
                'worldEditor' => Url::fromRoute('dungeoncrawler_content.world_management')->toString(),
                'districtEditor' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.dungeon_editor_edit', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
                'attachDistrict' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_district_attach')->toString(),
                'roomEditor' => str_replace('placeholder-room', '{room_id}', Url::fromRoute('dungeoncrawler_content.room_editor_edit', ['room_id' => 'placeholder-room'])->toString()),
              ],
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Renders the shared geographic district management surface.
   */
  public function worldManagement(Request $request): array {
    $storyline_draft_id = trim((string) $request->query->get('storyline_draft_id', ''));
    return [
      '#theme' => 'world_editor',
      '#cache' => ['max-age' => 0],
      '#back_url' => $storyline_draft_id !== ''
        ? Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
          'query' => ['draft_id' => $storyline_draft_id],
        ])->toString()
        : Url::fromRoute('dungeoncrawler_content.storyline_management')->toString(),
      '#back_label' => $storyline_draft_id !== '' ? 'Back to Storyline Editor' : 'Back to Storylines',
      '#attached' => [
        'library' => ['dungeoncrawler_content/world-management'],
        'drupalSettings' => [
          'dungeoncrawlerWorldManagement' => [
            'locationsUrl' => Url::fromRoute('dungeoncrawler_content.district_locations')->toString(),
            'relocationPreviewUrl' => Url::fromRoute('dungeoncrawler_content.district_relocation_preview')->toString(),
            'createUrl' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_draft_create')->toString(),
            'editorUrl' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.dungeon_editor_edit', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
            'storyline' => $this->currentUser()->hasPermission('edit canonical dungeoncrawler storylines') ? [
              'listUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_list')->toString(),
              'createUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_create')->toString(),
              'loadUrl' => $this->draftUrl('dungeoncrawler_content.api.storyline_builder_draft_get'),
              'saveUrl' => $this->draftUrl('dungeoncrawler_content.api.storyline_builder_draft_save'),
              'editorUrl' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder')->toString(),
            ] : NULL,
            'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
          ],
        ],
      ],
    ];
  }

  /**
   * Creates a draft from a published dungeon or a blank level.
   */
  public function createDraft(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }

    try {
      $this->enableLoadProgress($request);
      $body = $this->decodeBody($request);
      $dungeon_id = array_key_exists('dungeon_id', $body) && $body['dungeon_id'] !== NULL
        ? (string) $body['dungeon_id']
        : NULL;
      if (array_key_exists('kind', $body)) {
        if ($body['kind'] !== 'district' || $dungeon_id !== NULL) {
          throw new \InvalidArgumentException('new_district_request_invalid');
        }
        if (array_key_exists('h3_cell', $body)) {
          $world_id = $body['world_id'] ?? DungeonEditorService::DEFAULT_DISTRICT_WORLD_ID;
          $level_id = $body['level_id'] ?? 0;
          if (!is_string($body['h3_cell']) || !is_string($body['map_context_id'] ?? NULL)
            || !is_string($body['name'] ?? NULL) || !is_string($world_id) || !is_int($level_id)) {
            throw new \InvalidArgumentException('district_location_invalid');
          }
          if (array_key_exists('storyline_draft_id', $body)) {
            if ($this->districtInstantiation === NULL
              || !is_string($body['storyline_draft_id'] ?? NULL)
              || !is_int($body['expected_storyline_revision'] ?? NULL)
              || !is_string($body['chapter_id'] ?? NULL)
              || !is_string($body['purpose'] ?? NULL)) {
              throw new \InvalidArgumentException('district_storyline_binding_invalid');
            }
            return new JsonResponse(['data' => $this->districtInstantiation->createAndAttach(
              $body['h3_cell'],
              $body['map_context_id'],
              $body['name'],
              $world_id,
              $level_id,
              $body['storyline_draft_id'],
              $body['expected_storyline_revision'],
              $body['chapter_id'],
              $body['purpose'],
            )], 201);
          }
          return new JsonResponse(['data' => $this->dungeonEditor->createLocatedDistrictDraft(
            $body['h3_cell'], $body['map_context_id'], $body['name'], $world_id, $level_id,
          )], 201);
        }
        return new JsonResponse(['data' => $this->dungeonEditor->createDistrictDraft()], 201);
      }
      return new JsonResponse(['data' => $this->dungeonEditor->createDraft($dungeon_id)], 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Attaches an existing district to an editable storyline draft.
   */
  public function attachDistrict(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }

    try {
      $this->enableLoadProgress($request);
      $body = $this->decodeBody($request);
      $dungeon_id = $body['dungeon_id'] ?? NULL;
      $storyline_draft_id = $body['storyline_draft_id'] ?? NULL;
      if (!is_string($dungeon_id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $dungeon_id)
        || !is_string($storyline_draft_id) || trim($storyline_draft_id) === '') {
        throw new \InvalidArgumentException('district_attach_request_invalid');
      }
      if ($this->districtInstantiation === NULL) {
        throw new \RuntimeException('district_attachment_unavailable');
      }
      return new JsonResponse(['data' => $this->districtInstantiation->attachExistingDistrict(
        $dungeon_id,
        $storyline_draft_id,
      )]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Lists districts and native geometry around a cell at the selected resolution.
   */
  public function districtLocations(Request $request): JsonResponse {
    try {
      $cell = trim((string) $request->query->get('cell', ''));
      $latitude = $request->query->get('latitude');
      $longitude = $request->query->get('longitude');
      $resolution_input = $request->query->get('resolution', (string) H3SpatialHelper::DISTRICT_RESOLUTION);
      if (!is_string($resolution_input) || !preg_match('/^(?:[0-9]|10|14)$/', $resolution_input)) {
        throw new \InvalidArgumentException('h3_resolution_invalid');
      }
      $resolution = (int) $resolution_input;
      $tactical_parent = NULL;
      if ($latitude !== NULL || $longitude !== NULL) {
        if ($cell !== '' || !is_string($latitude) || !is_string($longitude) || !is_numeric($latitude) || !is_numeric($longitude)) {
          throw new \InvalidArgumentException('district_location_invalid');
        }

        $anchor = H3SpatialHelper::latLngToH3Index((float) $latitude, (float) $longitude, H3SpatialHelper::TACTICAL_RESOLUTION);
        $tactical_parent = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
        $cell = H3SpatialHelper::latLngToH3Index((float) $latitude, (float) $longitude, $resolution);
      }
      $neighbors = [];
      $geometry = [];
      $districts = $this->dungeonEditor->districtLocationCatalog();
      $visible_districts = $districts;
      $world_id = $request->query->get('world_id');
      $level_id = $request->query->get('level_id');
      if ($world_id !== NULL || $level_id !== NULL) {
        if (!is_string($world_id) || trim($world_id) === '' || trim($world_id) !== $world_id
          || !is_string($level_id) || filter_var($level_id, FILTER_VALIDATE_INT) === FALSE) {
          throw new \InvalidArgumentException('district_layer_identity_invalid');
        }
        $level_id = (int) $level_id;
        $visible_districts = array_values(array_filter(
          $districts,
          static fn(array $district): bool => ($district['world_id'] ?? NULL) === $world_id
            && ($district['level_id'] ?? NULL) === $level_id,
        ));
      }
      if ($request->query->get('explore', '0') === '1') {
        if ($resolution !== H3SpatialHelper::DISTRICT_RESOLUTION || $latitude === NULL || $longitude === NULL) {
          throw new \InvalidArgumentException('district_exploration_invalid');
        }
        return $this->districtExploration($cell, $visible_districts);
      }
      $district_groups = [];
      if ($resolution <= H3SpatialHelper::DISTRICT_RESOLUTION) {
        foreach ($visible_districts as $district) {
          $district_groups[] = [
            'h3_cell' => H3SpatialHelper::h3CellParent($district['h3_cell'], $resolution),
            'district_h3_cell' => $district['h3_cell'],
            'dungeon_id' => $district['dungeon_id'],
            'name' => $district['name'],
            'map_context_id' => $district['map_context_id'],
            'world_id' => $district['world_id'] ?? NULL,
            'level_id' => $district['level_id'] ?? NULL,
          ];
        }
      }
      $details = [];
      if ($cell !== '') {
        $cell = strtolower($cell);
        if (!preg_match('/^[0-9a-f]{1,16}$/', $cell)
          || H3SpatialHelper::h3CellResolution($cell) !== $resolution) {
          throw new \InvalidArgumentException('district_cell_invalid');
        }
        $neighbors = array_values(array_filter(H3SpatialHelper::h3GridDisk($cell, 1), static fn(string $neighbor): bool => $neighbor !== $cell));
        $indexes = [$cell => TRUE];
        foreach ($neighbors as $neighbor) {
          $indexes[$neighbor] = TRUE;
        }
        $overview = $request->query->get('overview', '');
        if (!is_string($overview)) {
          throw new \InvalidArgumentException('district_overview_invalid');
        }
        $overview_ids = $overview === '' ? [] : array_unique(explode(',', $overview));
        if (count($overview_ids) > 500) {
          throw new \InvalidArgumentException('district_overview_too_large');
        }
        $overview_all = $request->query->get('overview_all', '0');
        if (!is_string($overview_all) || !in_array($overview_all, ['0', '1'], TRUE)) {
          throw new \InvalidArgumentException('district_overview_invalid');
        }
        if ($overview_all === '1' && $resolution === H3SpatialHelper::DISTRICT_RESOLUTION) {
          foreach (H3SpatialHelper::h3GridDisk($cell, 8) as $index) {
            $indexes[$index] = TRUE;
          }
        }
        $context = $request->query->get('context', '');
        if (!is_string($context)) {
          throw new \InvalidArgumentException('district_context_invalid');
        }
        if ($resolution <= H3SpatialHelper::DISTRICT_RESOLUTION && ($overview_all === '1' || $overview_ids !== [])) {
          $seen = [];
          foreach ($visible_districts as $district) {
            $id = $district['dungeon_id'];
            $key = $overview_all === '1'
              ? json_encode([
                $id,
                $district['map_context_id'],
                $district['world_id'] ?? NULL,
                $district['level_id'] ?? NULL,
                $district['h3_cell'],
              ], JSON_THROW_ON_ERROR)
              : $id;
            if (($overview_all !== '1' && (!in_array($id, $overview_ids, TRUE)
              || $district['map_context_id'] !== trim($context))) || isset($seen[$key])) {
              continue;
            }
            $seen[$key] = TRUE;
            $parent = H3SpatialHelper::h3CellParent($district['h3_cell'], $resolution);
            if ($resolution < H3SpatialHelper::DISTRICT_RESOLUTION || $overview_all !== '1') {
              foreach (H3SpatialHelper::h3GridDisk($parent, 1) as $index) {
                $indexes[$index] = TRUE;
              }
            }
          }
          if ($overview_all === '1') {
            $published = [];
            foreach ($visible_districts as $district) {
              if ($district['status'] === 'published') {
                $published[$district['dungeon_id']] = $district;
              }
            }
            foreach ($this->dungeonEditor->districtSpatialCoverage($visible_districts) as $coverage) {
              $district = $published[$coverage['dungeon_id']];
              $parent = H3SpatialHelper::h3CellParent($coverage['h3_cell'], $resolution);
              $district_groups[] = [
                'h3_cell' => $parent,
                'district_h3_cell' => $coverage['h3_cell'],
                'dungeon_id' => $district['dungeon_id'],
                'name' => $district['name'],
                'map_context_id' => $district['map_context_id'],
                'world_id' => $district['world_id'] ?? NULL,
                'level_id' => $district['level_id'] ?? NULL,
              ];
              if ($resolution < H3SpatialHelper::DISTRICT_RESOLUTION) {
                foreach (H3SpatialHelper::h3GridDisk($parent, 1) as $index) {
                  $indexes[$index] = TRUE;
                }
              }

            }
          }
        }
        foreach (array_keys($indexes) as $index) {
          $geometry[] = [
            'h3_cell' => $index,
            'center' => H3SpatialHelper::h3CellCenter($index),
            'boundary' => H3SpatialHelper::h3CellBoundary($index),
          ];
        }
        if ($resolution === H3SpatialHelper::TACTICAL_RESOLUTION && trim($context) !== '') {
          $details = $this->dungeonEditor->districtTacticalDetails(trim($context), [$cell, ...$neighbors], $visible_districts);
        }
      }
      $response = new JsonResponse([
        'data' => [
          'districts' => $districts,
          'district_groups' => $district_groups,
          'resolution' => $resolution,
          'tactical_details' => $details,
          'cell' => $cell,
          'neighbors' => $neighbors,
          'geometry' => $geometry,
          'tactical_parent' => $tactical_parent,
        ],
      ]);
      $response->headers->set('Cache-Control', 'private, no-store');
      return $response;
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Loads a small R10 patch within 300 miles of a visible district center.
   */
  private function districtExploration(string $cell, array $districts): JsonResponse {
    $centers = [];
    foreach ($districts as $district) {
      $centers[$district['h3_cell']] = H3SpatialHelper::h3CellCenter($district['h3_cell']);
    }
    $geometry = [];
    foreach (H3SpatialHelper::h3GridDisk($cell, 4) as $index) {
      $center = H3SpatialHelper::h3CellCenter($index);
      foreach ($centers as $district_center) {
        $lat1 = deg2rad($center['latitude']);
        $lat2 = deg2rad($district_center['latitude']);
        $delta_lat = $lat2 - $lat1;
        $delta_lon = deg2rad($district_center['longitude'] - $center['longitude']);
        $a = sin($delta_lat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($delta_lon / 2) ** 2;
        $distance = 2 * 6371008.8 * asin(min(1, sqrt($a)));
        if ($distance <= 482803.2) {
          $geometry[] = ['h3_cell' => $index, 'center' => $center, 'boundary' => H3SpatialHelper::h3CellBoundary($index)];
          break;
        }
      }
    }
    $response = new JsonResponse(['data' => [
      'cell' => $cell,
      'eligible' => in_array($cell, array_column($geometry, 'h3_cell'), TRUE),
      'geometry' => $geometry,
    ]]);
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  /**
   * Checks destination occupancy and geometry without changing content.
   */
  public function districtRelocationPreview(Request $request): JsonResponse {
    try {
      $values = [];
      foreach (['dungeon_id', 'source_cell', 'map_context_id', 'target_cell'] as $name) {
        $value = $request->query->get($name);
        if (!is_string($value)) {
          throw new \InvalidArgumentException('district_relocation_request_invalid');
        }
        $values[] = $value;
      }
      $response = new JsonResponse(['data' => $this->dungeonEditor->districtRelocationPreview(...$values)]);
      $response->headers->set('Cache-Control', 'private, no-store');
      return $response;
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Opens a dungeon, reports its current status, or lists version history.
   */
  public function openDungeon(string $dungeon_id, Request $request): JsonResponse {
    try {
      if ($request->query->get('status') === '1') {
        $response = new JsonResponse(['data' => $this->dungeonEditor->validationStatus($dungeon_id)]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
      }
      $this->enableLoadProgress($request);
      if ($request->query->get('history') === '1') {
        return new JsonResponse(['data' => $this->dungeonEditor->history($dungeon_id)]);
      }
      $expected_version = trim((string) $request->query->get('version_id', ''));
      $dungeon = $this->dungeonEditor->openDungeon(
        $dungeon_id,
        $request->query->get('published') === '1',
        $expected_version !== '' ? $expected_version : NULL,
      );
      return new JsonResponse(['data' => $dungeon]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns one draft with its validation result.
   */
  public function getDraft(string $draft_id, Request $request): JsonResponse {
    try {
      $this->enableLoadProgress($request);
      $this->dungeonEditor->syncPublishedRoomPins($draft_id);
      return new JsonResponse(['data' => $this->dungeonEditor->getDraft($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns the resolved read model of one draft.
   */
  public function describe(string $draft_id, Request $request): JsonResponse {
    try {
      $this->enableLoadProgress($request);
      $this->dungeonEditor->syncPublishedRoomPins($draft_id);
      return new JsonResponse(['data' => $this->dungeonEditor->describe($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns read-only same-level H3 neighbor districts for a district draft.
   */
  public function districtContext(string $draft_id, Request $request): JsonResponse {
    try {
      $this->enableLoadProgress($request);
      $response = new JsonResponse(['data' => $this->dungeonEditor->describeDistrictContext($draft_id)]);
      $response->headers->set('Cache-Control', 'private, no-store');
      return $response;
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns progress only for the current user's requested load.
   */
  private function loadProgress(string $token): JsonResponse {
    if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $token)) {
      throw new \InvalidArgumentException('load_token_invalid');
    }
    $item = $this->loadProgressCache->get($this->loadProgressKey($token));
    $response = new JsonResponse(['data' => $item ? $item->data : NULL]);
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  private function enableLoadProgress(Request $request): void {
    $token = $request->query->get('load_token');
    if ($token === NULL) {
      return;
    }
    if (!is_string($token) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $token)) {
      throw new \InvalidArgumentException('load_token_invalid');
    }
    $key = $this->loadProgressKey($token);
    $this->loadProgressCache->set($key, ['phase' => 'preparing', 'completed' => 0, 'total' => NULL, 'rooms' => NULL], time() + 300);
    $this->dungeonEditor->setLoadProgressCallback(function (array $progress) use ($key): void {
      $this->loadProgressCache->set($key, $progress, time() + 300);
    });
  }

  private function loadProgressKey(string $token): string {
    return 'dungeon_editor_load:' . (int) $this->currentUser()->id() . ':' . $token;
  }

  /**
   * Applies one authoring command; the response carries the new read model.
   */
  public function command(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      if (array_key_exists('commands', $body)) {
        $commands = $body['commands'] ?? NULL;
        if (!is_array($commands)) {
          throw new \InvalidArgumentException('dungeon_command_list_invalid');
        }
        $result = $this->dungeonEditor->applyCommands($draft_id, $commands);
        return new JsonResponse(['data' => $result], 201);
      }
      $result = $this->dungeonEditor->applyCommand($draft_id, $body);
      return new JsonResponse(['data' => $result], $result['idempotent'] ? 200 : 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Projects a command list without persisting.
   */
  public function simulate(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $commands = $body['commands'] ?? NULL;
      if (!is_array($commands)) {
        throw new \InvalidArgumentException('dungeon_command_list_invalid');
      }
      $profile = $body['profile'] ?? 'editing';
      if (!is_string($profile)) {
        throw new \InvalidArgumentException('validation_profile_invalid');
      }
      return new JsonResponse(['data' => $this->dungeonEditor->simulateCommands($draft_id, $commands, $profile)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Validates a draft at `?profile=editing|publication`.
   */
  public function validate(string $draft_id, Request $request): JsonResponse {
    try {
      $profile = $request->query->get('profile', 'editing');
      if (!is_string($profile)) {
        throw new \InvalidArgumentException('validation_profile_invalid');
      }

      return new JsonResponse(['data' => $this->dungeonEditor->validateAndStoreDraft($draft_id, $profile)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Accepts or reopens one current warning, without waiving errors.
   */
  public function warningDecision(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      if (!is_int($body['expected_revision'] ?? NULL)
        || !is_array($body['warning_ids'] ?? NULL)
        || !is_string($body['warning_id'] ?? NULL)
        || !is_bool($body['expected_accepted'] ?? NULL)
        || !is_string($body['decision'] ?? NULL)) {
        throw new \InvalidArgumentException('dungeon_warning_decision_invalid');
      }
      $result = $this->dungeonEditor->decideWarnings(
        $draft_id, $body['expected_revision'], $body['warning_ids'], 'all',
        $body['decision'], $body['warning_id'], $body['expected_accepted'],
      );
      return new JsonResponse(['data' => $result]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns publication-profile readiness and active-campaign blockers.
   */
  public function publishReadiness(string $draft_id): JsonResponse {
    try {
      return new JsonResponse(['data' => $this->dungeonEditor->publicationReadiness($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Publishes a canonical dungeon version and connector projection.
   */
  public function publish(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      if (!is_int($body['expected_revision'] ?? NULL)) {
        throw new \InvalidArgumentException('expected_revision_required');
      }
      $result = $this->dungeonEditor->publish($draft_id, (int) $body['expected_revision'], (int) $this->currentUser()->id(), $body);
      return new JsonResponse(['data' => $result], 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns the published room library for the author drawer.
   */
  public function rooms(Request $request): JsonResponse {
    try {
      $token = $request->query->get('load_progress_token');
      if ($token !== NULL) {
        if (!is_string($token)) {
          throw new \InvalidArgumentException('load_token_invalid');
        }
        return $this->loadProgress($token);
      }
      return new JsonResponse(['data' => $this->dungeonEditor->roomLibrary()]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  private function draftUrl(string $route): string {
    return str_replace(
      self::DRAFT_PLACEHOLDER,
      '{draft_id}',
      Url::fromRoute($route, ['draft_id' => self::DRAFT_PLACEHOLDER])->toString()
    );
  }

  /**
   * Decodes a strict JSON object request body.
   */
  private function decodeBody(Request $request): array {
    if (!str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')) {
      throw new \InvalidArgumentException('content_type_must_be_json');
    }
    $content = (string) $request->getContent();
    $body = $content === '' ? [] : json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body) || ($body !== [] && array_is_list($body))) {
      throw new \InvalidArgumentException('json_object_required');
    }
    return $body;
  }

  /**
   * Validates Drupal's REST CSRF header token.
   */
  private function validateCsrf(Request $request): ?JsonResponse {
    $token = $request->headers->get('X-CSRF-Token');
    if (!$token || !$this->csrfToken->validate($token, CsrfRequestHeaderAccessCheck::TOKEN_KEY)) {
      return new JsonResponse([
        'error' => [
          'code' => 'csrf_token_invalid',
          'message' => 'A valid X-CSRF-Token is required.',
        ],
      ], 403);
    }
    return NULL;
  }

  /**
   * Maps domain failures to the stable codes in 12-api-and-error-contracts.md.
   */
  private function errorResponse(\Throwable $exception): JsonResponse {
    $code = $exception->getMessage();
    $messages = [
      'revision_conflict' => 'The draft was changed in another session or tab. Reload the latest state before trying again.',
      'base_version_conflict' => 'The published dungeon version changed since this draft was based on. Reload the latest state before trying again.',
      'dungeon_draft_not_active' => 'This draft is no longer editable because it has already been published. Reload the editor or start a new draft to make more changes.',
    ];
    $base_code = strtok($code, ':');
    $error = [
      'code' => $code,
      'message' => $messages[$base_code] ?? str_replace('_', ' ', ucfirst($base_code)),
    ];
    if ($exception instanceof DungeonEditorFindingsInterface) {
      $error['findings'] = $exception->getFindings();
    }
    $status = match (TRUE) {
      $exception instanceof \JsonException,
      $exception instanceof \InvalidArgumentException => 400,
      $exception instanceof \OutOfBoundsException => 404,
      $exception instanceof \UnexpectedValueException => 403,
      in_array($base_code, [
        'revision_conflict', 'idempotency_conflict', 'base_version_conflict',
        'connector_identity_conflict',
        'dungeon_draft_creation_in_progress', 'published_dungeon_version_changed',
        'dungeon_draft_not_active',
      ], TRUE) => 409,
      $exception instanceof \DomainException => 422,
      default => 500,
    };
    if ($status === 500) {
      $this->getLogger('dungeoncrawler_content')->error('Dungeon Editor failure: @message', ['@message' => $exception->getMessage()]);
      $error = ['code' => 'dungeon_editor_internal_error', 'message' => 'Dungeon editor internal error'];
    }
    elseif ($status === 422) {
      $this->getLogger('dungeoncrawler_content')->warning('Dungeon Editor domain rejection: @code', ['@code' => $code]);
    }
    $response = new JsonResponse(['error' => $error], $status);
    $response->headers->set('X-Dungeon-Editor-Error-Code', substr($code, 0, 200));
    return $response;
  }

}
