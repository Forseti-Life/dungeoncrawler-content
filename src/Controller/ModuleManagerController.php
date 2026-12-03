<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionArchiveInspectorService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionArchiveNormalizationService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleArchiveExplorerService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionCatalogService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionGapAnalysisService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionPlanService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionReleaseService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionReadException;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Module Manager: discovery + read-only intake preview.
 */
class ModuleManagerController extends ControllerBase {

  private ?array $storylineMatches = NULL;

  public function __construct(
    private readonly ModuleConversionCatalogService $catalog,
    private readonly ModuleConversionArchiveInspectorService $archiveInspector,
    private readonly ModuleArchiveExplorerService $explorer,
    private readonly ModuleConversionPlanService $planService,
    private readonly ModuleConversionReleaseService $releaseService,
    private readonly CsrfTokenGenerator $csrfToken,
    private readonly ModuleConversionGapAnalysisService $gapAnalysis,
    private readonly ModuleConversionArchiveNormalizationService $archiveNormalizer,
    private readonly StorylineManagerService $storylineManager,
    private readonly StorylineAuthoringDraftService $storylineDrafts,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.module_conversion.catalog'),
      $container->get('dungeoncrawler_content.module_conversion.archive_inspector'),
      $container->get('dungeoncrawler_content.module_conversion.explorer'),
      $container->get('dungeoncrawler_content.module_conversion.plan'),
      $container->get('dungeoncrawler_content.module_conversion.release'),
      $container->get('csrf_token'),
      $container->get('dungeoncrawler_content.module_conversion.gap_analysis'),
      $container->get('dungeoncrawler_content.module_conversion.archive_normalizer'),
      $container->get('dungeoncrawler_content.storyline_manager'),
      $container->get('dungeoncrawler_content.storyline_authoring_drafts'),
    );
  }

  /**
   * Render the Module Manager starting page.
   */
  public function page(): array {
    $settings = $this->moduleManagerSettings();
    return [
      '#theme' => 'module_manager_library',
      '#wizard_url' => Url::fromRoute('dungeoncrawler_content.module_manager_wizard')->toString(),
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/character-sheet',
          'dungeoncrawler_content/storyline-management',
          'dungeoncrawler_content/module-manager',
        ],
        'drupalSettings' => [
          'dungeoncrawlerContent' => [
            'moduleManager' => $settings,
          ],
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Render the module import wizard workspace.
   */
  public function wizardPage(Request $request): array {
    $initial = [];
    $release_id = trim((string) $request->query->get('release_id', ''));
    if ($release_id !== '') {
      $initial['release_id'] = $release_id;
    }
    $archive_path = trim((string) $request->query->get('archive_path', ''));
    if ($archive_path !== '') {
      $initial['archive_path'] = $archive_path;
    }
    $expected_sha256 = strtolower(trim((string) $request->query->get('expected_sha256', '')));
    if ($expected_sha256 !== '') {
      $initial['expected_sha256'] = $expected_sha256;
    }
    return [
      '#theme' => 'module_manager',
      '#manager_url' => Url::fromRoute('dungeoncrawler_content.module_manager')->toString(),
      '#attached' => [
        'library' => ['dungeoncrawler_content/module-manager'],
        'drupalSettings' => [
          'dungeoncrawlerContent' => [
            'moduleManager' => $this->moduleManagerSettings($initial),
          ],
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Shared client settings payload for module manager surfaces.
   *
   * @param array<string,mixed> $initial
   *   Optional initial values from navigation context.
   *
   * @return array<string,mixed>
   */
  private function moduleManagerSettings(array $initial = []): array {
    return [
      'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
      'initial' => $initial,
      'urls' => [
        'catalog' => Url::fromRoute('dungeoncrawler_content.module_manager_catalog')->toString(),
        'localArchives' => Url::fromRoute('dungeoncrawler_content.module_manager_local_archives')->toString(),
        'localArchiveOverview' => Url::fromRoute('dungeoncrawler_content.module_manager_local_archive_overview')->toString(),
        'stageInstalledModule' => Url::fromRoute('dungeoncrawler_content.module_manager_stage_installed', ['module_id' => '00000000'])->toString(),
        'inspect' => Url::fromRoute('dungeoncrawler_content.module_manager_inspect')->toString(),
        'generateDefinition' => Url::fromRoute('dungeoncrawler_content.module_manager_generate_definition')->toString(),
        'createDefinition' => Url::fromUri('base:/api/canonical-definitions/__family__')->toString(),
        'bindDefinition' => Url::fromUri('base:/api/module-manager/releases/__release_id__/bind-definition')->toString(),
        'actorPlacementReview' => Url::fromUri('base:/api/module-manager/releases/__release_id__/actor-placement-review')->toString(),
        'releases' => Url::fromRoute('dungeoncrawler_content.module_manager_releases')->toString(),
        'releaseCoverage' => Url::fromUri('base:/api/module-manager/releases/__release_id__/coverage')->toString(),
        'releaseValidation' => Url::fromUri('base:/api/module-manager/releases/__release_id__/validation')->toString(),
        'releaseReceipts' => Url::fromUri('base:/api/module-manager/releases/__release_id__/receipts')->toString(),
        'releasePublish' => Url::fromUri('base:/api/module-manager/releases/__release_id__/publish')->toString(),
        'releaseExecution' => Url::fromUri('base:/api/module-manager/releases/__release_id__/execution')->toString(),
        'releaseExecutionRun' => Url::fromUri('base:/api/module-manager/releases/__release_id__/execution/run')->toString(),
        'moduleExplorerPage' => Url::fromRoute('dungeoncrawler_content.module_explorer')->toString(),
        'gmChat' => Url::fromRoute('dungeoncrawler_content.module_manager_gm_chat')->toString(),
        'managerPage' => Url::fromRoute('dungeoncrawler_content.module_manager')->toString(),
        'wizardPage' => Url::fromRoute('dungeoncrawler_content.module_manager_wizard')->toString(),
      ],
    ];
  }

  /**
   * Read-only discovery catalog.
   */
  public function catalog(): JsonResponse {
    try {
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-catalog-v1',
          'generated_at' => gmdate(DATE_RFC3339),
          'references' => $this->catalog->listAdventureReferences(),
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Read-only list of inspectable local module archives.
   */
  public function localArchives(): JsonResponse {
    try {
      $archives = [];
      $downloaded = array_values(array_filter(
        $this->explorer->archives(),
        static fn(array $archive): bool => !str_ends_with(strtolower((string) ($archive['name'] ?? '')), '-normalized.zip'),
      ));
      usort($downloaded, static fn(array $left, array $right): int => strnatcasecmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? '')));
      foreach ($downloaded as $archive) {
        $name = (string) ($archive['name'] ?? '');
        $archives[] = [
          'name' => $name,
          'bytes' => (int) ($archive['bytes'] ?? 0),
          'sha256' => (string) ($archive['sha256'] ?? ''),
          'archive_path' => $this->explorer->archivePath($name),
        ];
      }

      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-local-archives-v1',
          'archives' => $archives,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Stage one installed Foundry content/adventure module for ZIP intake.
   */
  public function stageInstalledModule(string $module_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      return new JsonResponse([
        'data' => [
          'archive' => $this->explorer->stageInstalledContentModule($module_id),
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Read-only per-module readiness overview for local archives.
   */
  public function localArchiveOverview(Request $request): JsonResponse {
    $this->expandModuleConversionMemoryBudget();
    try {
      $limit = max(1, min(250, (int) $request->query->get('limit', 250)));
      $archives = array_values(array_filter(
        $this->explorer->archives(),
        static fn(array $archive): bool => !str_ends_with(strtolower((string) ($archive['name'] ?? '')), '-normalized.zip'),
      ));
      usort($archives, static fn(array $left, array $right): int => strnatcasecmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? '')));
      $overview = [];
      foreach (array_slice($archives, 0, $limit) as $archive) {
        $name = (string) ($archive['name'] ?? '');
        $path = $this->explorer->archivePath($name);
        try {
          $inventory = $this->archiveInspector->inspectArchive($path);
          $manifest = [
            'id' => (string) ($inventory['manifest']['id'] ?? ''),
            'title' => (string) ($inventory['manifest']['title'] ?? ''),
            'version' => (string) ($inventory['manifest']['version'] ?? ''),
          ];
          $overview[] = [
            'name' => $name,
            'archive_path' => $path,
            'bytes' => (int) ($archive['bytes'] ?? 0),
            'sha256' => (string) ($archive['sha256'] ?? ''),
            'manifest' => $manifest,
            'analysis' => $this->moduleStateAnalysisFromInventory($inventory),
            'already_imported' => $this->matchingStoryline($manifest),
          ];
        }
        catch (\Throwable $exception) {
          $overview[] = [
            'name' => $name,
            'archive_path' => $path,
            'bytes' => (int) ($archive['bytes'] ?? 0),
            'sha256' => (string) ($archive['sha256'] ?? ''),
            'error' => [
              'code' => $exception->getMessage() ?: 'module_overview_error',
            ],
          ];
        }
      }
      $staged_names = array_fill_keys(array_map(
        static fn(array $archive): string => (string) ($archive['name'] ?? ''),
        $archives,
      ), TRUE);
      $staged_archives = array_column($archives, NULL, 'name');
      foreach ($this->explorer->installedContentModules() as $installed) {
        $archive_name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) (($installed['module_id'] ?? '') . '-' . ($installed['version'] ?? ''))) . '.zip';
        $manifest = [
          'id' => (string) ($installed['module_id'] ?? ''),
          'title' => (string) ($installed['title'] ?? ''),
          'version' => (string) ($installed['version'] ?? ''),
        ];
        if (isset($staged_names[$archive_name])) {
          foreach ($overview as &$overview_row) {
            if ((string) ($overview_row['name'] ?? '') !== $archive_name) {
              continue;
            }
            $overview_row['installed'] = TRUE;
            $overview_row['module_id'] = (string) ($installed['module_id'] ?? '');
            $overview_row['pack_types'] = array_values((array) ($installed['pack_types'] ?? []));
            $overview_row['pack_count'] = (int) ($installed['pack_count'] ?? 0);
            $overview_row['staged'] = TRUE;
            $overview_row['staged_archive_name'] = $archive_name;
            $overview_row['already_imported'] = $overview_row['already_imported'] ?? $this->matchingStoryline($manifest);
            break;
          }
          unset($overview_row);
          continue;
        }
        $overview[] = [
          'name' => (string) ($installed['title'] ?? $installed['module_id'] ?? 'Installed module'),
          'manifest' => $manifest,
          'installed' => TRUE,
          'module_id' => (string) ($installed['module_id'] ?? ''),
          'pack_types' => array_values((array) ($installed['pack_types'] ?? [])),
          'pack_count' => (int) ($installed['pack_count'] ?? 0),
          'staged' => isset($staged_names[$archive_name]),
          'staged_archive_name' => $archive_name,
          'archive_path' => isset($staged_archives[$archive_name]) ? $this->explorer->archivePath($archive_name) : NULL,
          'sha256' => isset($staged_archives[$archive_name]) ? (string) ($staged_archives[$archive_name]['sha256'] ?? '') : '',
          'already_imported' => $this->matchingStoryline($manifest),
          'analysis' => [
            'state' => 'installed_foundry_content',
            'score' => NULL,
            'grade' => 'n/a',
            'summary' => 'Installed Foundry content/adventure module. Stage it as a ZIP before import analysis.',
            'counts' => [],
          ],
        ];
      }
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-local-archive-overview-v1',
          'overview' => $overview,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Run one module-import ETL agent request.
   *
   * Chat is an interface over deterministic conversion tools, not a separate
   * conversion implementation.
   */
  public function gmChat(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    $this->expandModuleConversionMemoryBudget();
    try {
      $body = $this->decodeBody($request);
      $message = trim((string) ($body['message'] ?? ''));
      $archive_path = trim((string) ($body['archive_path'] ?? ''));
      $expected_sha256 = strtolower(trim((string) ($body['expected_sha256'] ?? '')));
      if ($message === '') {
        throw new \InvalidArgumentException('module_manager_gm_message_required');
      }
      $requested_tool = trim((string) ($body['tool'] ?? ''));
      $arguments = is_array($body['arguments'] ?? NULL) ? $body['arguments'] : [];
      if ($requested_tool !== '') {
        return new JsonResponse(['data' => [
          'tool' => $requested_tool,
          'tool_result' => $this->executeImportGmTool($requested_tool, $arguments + $body, (int) $this->currentUser()->id()),
          'available_tools' => $this->importGmToolManifest(),
          'mode' => 'etl_tools',
        ]]);
      }
      if ($archive_path === '') {
        throw new \InvalidArgumentException('module_manager_gm_archive_required');
      }
      $normalization = $this->archiveNormalizer->normalize($archive_path, $expected_sha256);
      $archive_path = (string) $normalization['normalized_archive_path'];
      $expected_sha256 = (string) $normalization['normalized_sha256'];
      $inventory = $this->archiveInspector->inspectArchive($archive_path);
      $module_title = (string) ($inventory['manifest']['title'] ?? $inventory['manifest']['id'] ?? 'the selected module');
      $analysis = $this->moduleStateAnalysisFromInventory($inventory);
      unset($inventory);
      $counts = is_array($analysis['counts'] ?? NULL) ? $analysis['counts'] : [];
      $known_gaps = is_array($analysis['known_gaps'] ?? NULL) ? $analysis['known_gaps'] : [];
      $tool = str_contains(mb_strtolower($message), 'unsupported')
        || str_contains(mb_strtolower($message), 'gap')
        ? 'classify_module_resources'
        : 'plan_module_conversion';
      $unsupported = array_values(array_filter(
        $known_gaps,
        static fn(mixed $gap): bool => is_array($gap) && (int) ($gap['count'] ?? 0) > 0,
      ));
      $answer = sprintf(
        'ETL tool %s inspected %s. Readiness is %s/100 (%s). The module contains %d dungeons, %d rooms, %d actors, %d items, and %d journal/quest objects. %s',
        $tool,
        $module_title,
        (string) ($analysis['score'] ?? 'n/a'),
        (string) ($analysis['grade'] ?? 'n/a'),
        (int) ($counts['dungeons'] ?? 0),
        (int) ($counts['rooms'] ?? 0),
        (int) ($counts['actors'] ?? 0),
        (int) ($counts['items'] ?? 0),
        (int) ($counts['journal_quest_items'] ?? 0),
        $unsupported === []
          ? 'No unsupported source families were found.'
          : 'Known unsupported families are: ' . implode(', ', array_map(
            static fn(array $gap): string => (string) ($gap['family'] ?? 'unknown')
              . ' (' . (int) ($gap['count'] ?? 0) . ')',
            $unsupported,
          )) . '.',
      );
      $normalization_notice = (bool) ($normalization['already_normalized'] ?? FALSE)
        ? 'Archive images already use the importer standard. '
        : sprintf(
          'Normalized %d raster image(s) without changing dimensions and preserved all other archive entries. ',
          (int) ($normalization['counts']['images'] ?? 0),
        );
      $answer = $normalization_notice . $answer;
      $next_steps = array_values(array_filter(array_map(
        static fn(mixed $step): ?string => is_array($step)
          ? trim((string) ($step['description'] ?? ''))
          : NULL,
        (array) ($analysis['wizard_steps'] ?? []),
      )));
      return new JsonResponse(['data' => [
        'answer' => $answer,
        'next_steps' => $next_steps,
        'mode' => 'etl_tools',
        'tool' => $tool,
        'normalization' => $normalization,
        'available_tools' => $this->importGmToolManifest(),
      ]]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  private function importGmToolManifest(): array {
    return [
      ['name' => 'list_local_archives', 'authority' => 'ModuleArchiveExplorerService', 'mutating' => FALSE, 'arguments' => []],
      ['name' => 'normalize_archive_images', 'authority' => 'ModuleConversionArchiveNormalizationService', 'mutating' => FALSE, 'arguments' => ['archive_path', 'expected_sha256']],
      ['name' => 'inspect_module_archive', 'authority' => 'ModuleConversionArchiveInspectorService', 'mutating' => FALSE, 'arguments' => ['archive_path', 'expected_sha256']],
      ['name' => 'build_conversion_plan', 'authority' => 'ModuleConversionPlanService', 'mutating' => FALSE, 'arguments' => ['archive_path', 'decisions']],
      ['name' => 'analyze_conversion_gaps', 'authority' => 'ModuleConversionGapAnalysisService', 'mutating' => FALSE, 'arguments' => ['archive_path', 'resource_id', 'decisions']],
      ['name' => 'generate_definition_proposal', 'authority' => 'ModuleConversionGapAnalysisService', 'mutating' => FALSE, 'arguments' => ['archive_path', 'resource_id', 'expected_sha256', 'expected_plan_hash']],
      ['name' => 'list_conversion_releases', 'authority' => 'ModuleConversionReleaseService', 'mutating' => FALSE, 'arguments' => ['limit']],
      ['name' => 'register_conversion_release', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['archive_path', 'expected_sha256', 'expected_plan_hash', 'release']],
      ['name' => 'validate_scene_coverage', 'authority' => 'ModuleConversionReleaseService', 'mutating' => FALSE, 'arguments' => ['release_id']],
      ['name' => 'validate_conversion_release', 'authority' => 'ModuleConversionReleaseService', 'mutating' => FALSE, 'arguments' => ['release_id', 'profile', 'dungeon_id', 'version_id']],
      ['name' => 'review_actor_placement', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'review']],
      ['name' => 'bind_reviewed_definition', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'review']],
      ['name' => 'register_execution_step', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'step']],
      ['name' => 'run_planned_conversion', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'request']],
      ['name' => 'register_native_receipts', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'receipts']],
      ['name' => 'publish_conversion_release', 'authority' => 'ModuleConversionReleaseService', 'mutating' => TRUE, 'arguments' => ['release_id', 'manifest']],
    ];
  }

  /**
   * Delegates one explicitly named tool to the existing import framework.
   *
   * @param array<string,mixed> $args
   *
   * @return array<string,mixed>
   */
  private function executeImportGmTool(string $tool, array $args, int $uid): array {
    $known = array_column($this->importGmToolManifest(), NULL, 'name');
    if (!isset($known[$tool])) {
      throw new \InvalidArgumentException('module_import_gm_tool_unknown:' . $tool);
    }
    $archive_path = trim((string) ($args['archive_path'] ?? ''));
    $expected_sha256 = strtolower(trim((string) ($args['expected_sha256'] ?? '')));
    $decisions = is_array($args['decisions'] ?? NULL) ? $args['decisions'] : [];
    $release_id = trim((string) ($args['release_id'] ?? ''));

    return match ($tool) {
      'list_local_archives' => ['archives' => $this->explorer->archives()],
      'normalize_archive_images' => $this->archiveNormalizer->normalize($archive_path, $expected_sha256),
      'inspect_module_archive' => $this->summarizeImportInventory($this->inspectImportToolArchive($archive_path, $expected_sha256)),
      'build_conversion_plan' => $this->summarizeImportPlan($this->buildImportToolPlan($archive_path, $expected_sha256, $decisions)),
      'analyze_conversion_gaps' => $this->analyzeImportToolGaps($archive_path, $expected_sha256, $decisions, trim((string) ($args['resource_id'] ?? ''))),
      'generate_definition_proposal' => $this->generateImportToolDefinition($args),
      'list_conversion_releases' => ['releases' => $this->releaseService->listCampaignSourceSummaries(max(1, (int) ($args['limit'] ?? 100)))],
      'register_conversion_release' => $this->registerImportToolRelease($archive_path, $expected_sha256, trim((string) ($args['expected_plan_hash'] ?? '')), $decisions, $uid, is_array($args['release'] ?? NULL) ? $args['release'] : []),
      'validate_scene_coverage' => $this->requireImportToolRelease($release_id)->sceneCoverageReport($release_id),
      'validate_conversion_release' => $this->validateImportToolRelease($release_id, $args),
      'review_actor_placement' => $this->releaseService->registerActorPlacementReview($release_id, (array) ($args['review'] ?? []), $uid),
      'bind_reviewed_definition' => $this->releaseService->bindReviewedDefinition($release_id, (array) ($args['review'] ?? []), $uid),
      'register_execution_step' => $this->releaseService->registerExecutionStep($release_id, (array) ($args['step'] ?? []), $uid),
      'run_planned_conversion' => $this->releaseService->executePlannedCommands($release_id, (array) ($args['request'] ?? []), $uid),
      'register_native_receipts' => $this->releaseService->registerNativeReceipts($release_id, (array) ($args['receipts'] ?? []), $uid),
      'publish_conversion_release' => $this->releaseService->registerPublishedManifest($release_id, (array) ($args['manifest'] ?? []), $uid),
      default => throw new \LogicException('module_import_gm_tool_unreachable'),
    };
  }

  private function requireImportToolRelease(string $release_id): ModuleConversionReleaseService {
    if ($release_id === '') {
      throw new \InvalidArgumentException('module_release_id_required');
    }
    return $this->releaseService;
  }

  /**
   * @param array<string,mixed> $args
   *
   * @return array<string,mixed>
   */
  private function validateImportToolRelease(string $release_id, array $args): array {
    $options = ['profile' => (string) ($args['profile'] ?? 'storyline_import')];
    $dungeon_id = trim((string) ($args['dungeon_id'] ?? ''));
    $version_id = trim((string) ($args['version_id'] ?? ''));
    if ($dungeon_id !== '' && $version_id !== '') {
      $options['manifest'] = ['dungeon_id' => $dungeon_id, 'version_id' => $version_id];
    }
    return $this->requireImportToolRelease($release_id)->validateConversion($release_id, $options);
  }

  /**
   * @return array<string,mixed>
   */
  private function inspectImportToolArchive(string $archive_path, string $expected_sha256): array {
    $this->expandModuleConversionMemoryBudget();
    $normalization = $this->archiveNormalizer->normalize($archive_path, $expected_sha256);
    $inventory = $this->archiveInspector->inspectArchive((string) $normalization['normalized_archive_path']);
    $inventory['normalization'] = $normalization;
    return $inventory;
  }

  private function expandModuleConversionMemoryBudget(): void {
    $current = ini_get('memory_limit');
    if ($current === FALSE || $current === '-1') {
      return;
    }
    $unit = strtolower(substr(trim($current), -1));
    $number = (int) $current;
    $bytes = match ($unit) {
      'g' => $number * 1024 * 1024 * 1024,
      'm' => $number * 1024 * 1024,
      'k' => $number * 1024,
      default => $number,
    };
    if ($bytes < 512 * 1024 * 1024) {
      ini_set('memory_limit', '512M');
    }
  }

  /**
   * @param array<string,mixed> $inventory
   *
   * @return array<string,mixed>
   */
  private function summarizeImportInventory(array $inventory): array {
    $packs = array_map(
      static fn(array $pack): array => array_intersect_key($pack, array_flip(['pack_name', 'format', 'status', 'document_count'])),
      array_values(array_filter((array) ($inventory['packs'] ?? []), 'is_array')),
    );
    return [
      'schema_version' => $inventory['schema_version'] ?? '',
      'manifest' => $inventory['manifest'] ?? [],
      'archive' => $inventory['archive'] ?? [],
      'resource_summary' => $inventory['resource_summary'] ?? [],
      'packs' => $packs,
      'findings' => array_slice((array) ($inventory['findings'] ?? []), 0, 50),
      'resource_samples' => array_slice(array_map(
        static fn(array $resource): array => array_intersect_key($resource, array_flip([
          'resource_id', 'resource_type', 'label', 'source_collection', 'disposition', 'missing_source_fields',
        ])),
        array_values(array_filter((array) ($inventory['resources'] ?? []), 'is_array')),
      ), 0, 20),
    ];
  }

  /**
   * @param array<string,mixed> $plan
   *
   * @return array<string,mixed>
   */
  private function summarizeImportPlan(array $plan): array {
    return [
      'schema_version' => $plan['schema_version'] ?? '',
      'plan_hash' => $plan['plan_hash'] ?? '',
      'archive_sha256' => $plan['archive_sha256'] ?? '',
      'counts' => $plan['counts'] ?? [],
      'is_publishable' => $plan['is_publishable'] ?? FALSE,
      'required_receipt_count' => count((array) ($plan['required_receipt_resource_ids'] ?? [])),
      'resource_samples' => array_slice(array_map(
        static fn(array $resource): array => array_intersect_key($resource, array_flip([
          'resource_id', 'resource_type', 'action', 'target', 'disposition', 'blocked_by', 'etl_tool',
        ])),
        array_values(array_filter((array) ($plan['resources'] ?? []), 'is_array')),
      ), 0, 20),
    ];
  }

  /**
   * @param array<string,mixed> $decisions
   *
   * @return array<string,mixed>
   */
  private function buildImportToolPlan(string $archive_path, string $expected_sha256, array $decisions): array {
    return $this->planService->buildPlan($this->inspectImportToolArchive($archive_path, $expected_sha256), $decisions);
  }

  /**
   * @param array<string,mixed> $decisions
   *
   * @return array<string,mixed>
   */
  private function analyzeImportToolGaps(string $archive_path, string $expected_sha256, array $decisions, string $resource_id): array {
    $plan = $this->buildImportToolPlan($archive_path, $expected_sha256, $decisions);
    $resources = array_column($plan['resources'] ?? [], NULL, 'resource_id');
    if ($resource_id !== '') {
      if (!isset($resources[$resource_id]) || !is_array($resources[$resource_id])) {
        throw new \OutOfBoundsException('module_conversion_resource_not_found');
      }
      return $this->gapAnalysis->analyzeResource($resources[$resource_id]);
    }
    return $this->collectGenerationGaps($plan);
  }

  /**
   * @param array<string,mixed> $args
   *
   * @return array<string,mixed>
   */
  private function generateImportToolDefinition(array $args): array {
    $resource_id = trim((string) ($args['resource_id'] ?? ''));
    $plan = $this->buildImportToolPlan(
      trim((string) ($args['archive_path'] ?? '')),
      strtolower(trim((string) ($args['expected_sha256'] ?? ''))),
      is_array($args['decisions'] ?? NULL) ? $args['decisions'] : [],
    );
    if (strtolower(trim((string) ($args['expected_plan_hash'] ?? ''))) !== (string) ($plan['plan_hash'] ?? '')) {
      throw new \InvalidArgumentException('module_conversion_plan_hash_mismatch');
    }
    $resources = array_column($plan['resources'] ?? [], NULL, 'resource_id');
    $resource = $resources[$resource_id] ?? NULL;
    if (!is_array($resource)) {
      throw new \OutOfBoundsException('module_conversion_resource_not_found');
    }
    $seed = (int) ($args['seed'] ?? hexdec(substr(hash('sha256', (string) ($args['expected_sha256'] ?? '') . ':' . $resource_id), 0, 7)));
    return $this->gapAnalysis->generateDefinitionProposal($resource, $seed);
  }

  /**
   * @param array<string,mixed> $decisions
   * @param array<string,mixed> $overrides
   *
   * @return array<string,mixed>
   */
  private function registerImportToolRelease(string $archive_path, string $expected_sha256, string $expected_plan_hash, array $decisions, int $uid, array $overrides): array {
    $inventory = $this->inspectImportToolArchive($archive_path, $expected_sha256);
    $plan = $this->planService->buildPlan($inventory, $decisions);
    if ($expected_plan_hash === '' || !hash_equals(strtolower($expected_plan_hash), (string) ($plan['plan_hash'] ?? ''))) {
      throw new \InvalidArgumentException('module_conversion_plan_hash_mismatch');
    }
    return $this->releaseService->registerRelease($inventory, $plan, NULL, $uid, $overrides);
  }

  /**
   * Inspect one archive and return inventory + deterministic dry-run plan.
   */
  public function inspect(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    $this->expandModuleConversionMemoryBudget();
    try {
      $body = $this->decodeBody($request);
      if (array_key_exists('mapping', $body) && $body['mapping'] !== NULL && $body['mapping'] !== []) {
        throw new ModuleConversionReadException('module_release_mapping_requires_native_receipts', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_release_mapping_requires_native_receipts',
          'pointer' => '/mapping',
          'message' => 'Intake cannot create or validate native conversion mappings.',
          'context' => [],
        ]], 422);
      }
      $archive_path = trim((string) ($body['archive_path'] ?? ''));
      if ($archive_path === '') {
        throw new ModuleConversionReadException('module_conversion_archive_path_required', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_conversion_archive_path_required',
          'pointer' => '/archive_path',
          'message' => 'archive_path is required.',
          'context' => [],
        ]], 400);
      }
      if (isset($body['limits']) && !is_array($body['limits'])) {
        throw new \InvalidArgumentException('module_conversion_limits_invalid');
      }
      if (isset($body['decisions']) && !is_array($body['decisions'])) {
        throw new \InvalidArgumentException('module_conversion_decisions_invalid');
      }
      $limits = $body['limits'] ?? [];
      $expected_sha256 = strtolower(trim((string) ($body['expected_sha256'] ?? '')));
      $normalization = $this->archiveNormalizer->normalize($archive_path, $expected_sha256);
      $archive_path = (string) $normalization['normalized_archive_path'];
      $inventory = $this->archiveInspector->inspectArchive($archive_path, $limits);
      $normalized_sha256 = (string) $normalization['normalized_sha256'];

      $expected_sha256 = $normalized_sha256;

      $decisions = $body['decisions'] ?? [];
      $plan = $this->planService->buildPlan($inventory, $decisions);
      $generationGaps = $this->collectGenerationGaps($plan);
      $expected_plan_hash = strtolower(trim((string) ($body['expected_plan_hash'] ?? '')));
      $register_release = (bool) ($body['register_release'] ?? FALSE);
      if ($register_release && $expected_plan_hash === '') {
        throw new ModuleConversionReadException('module_conversion_plan_hash_required_for_release', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_conversion_plan_hash_required_for_release',
          'pointer' => '/expected_plan_hash',
          'message' => 'expected_plan_hash is required when register_release=true to prevent stale release registration.',
          'context' => [],
        ]], 422);
      }
      if ($register_release && $expected_sha256 === '') {
        throw new ModuleConversionReadException('module_conversion_archive_hash_required_for_release', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_conversion_archive_hash_required_for_release',
          'pointer' => '/expected_sha256',
          'message' => 'expected_sha256 is required when register_release=true to pin release bytes.',
          'context' => [],
        ]], 422);
      }
      if ($expected_plan_hash !== '' && strtolower((string) ($plan['plan_hash'] ?? '')) !== $expected_plan_hash) {
        throw new ModuleConversionReadException('module_conversion_plan_hash_mismatch', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_conversion_plan_hash_mismatch',
          'pointer' => '/expected_plan_hash',
          'message' => 'Expected plan hash does not match the deterministic plan for the current bytes and decisions.',
          'context' => [
            'expected_plan_hash' => $expected_plan_hash,
            'actual_plan_hash' => (string) ($plan['plan_hash'] ?? ''),
          ],
        ]], 409);
      }
      $release = NULL;
      if ($register_release) {
        $mapping = is_array($body['mapping'] ?? NULL) ? $body['mapping'] : NULL;
        $overrides = is_array($body['release'] ?? NULL) ? $body['release'] : [];
        $release = $this->releaseService->registerRelease($inventory, $plan, $mapping, (int) $this->currentUser()->id(), $overrides);
      }
      $import_validation = $this->releaseService->validateStorylineImportPlan($plan);
      $import_validation['import_checklist_total'] = count($import_validation['import_checklist']);
      $import_validation['import_checklist'] = array_slice($import_validation['import_checklist'], 0, 250);
      $import_validation['truncated'] = $import_validation['import_checklist_total'] > 250;
      return new JsonResponse([
        'data' => [
          'inventory' => $inventory,
          'plan' => $plan,
          'generation_gaps' => $generationGaps,
          'module_state_analysis' => $this->moduleStateAnalysis($inventory, $plan, $generationGaps),
          'storyline_import_validation' => $import_validation,
          'normalization' => $normalization,
          'release' => $release,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Request one validated original definition proposal; never publish it.
   */
  public function generateDefinition(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $archive_path = $body['archive_path'] ?? NULL;
      $expected_sha256 = $body['expected_sha256'] ?? NULL;
      $expected_plan_hash = $body['expected_plan_hash'] ?? NULL;
      $resource_id = $body['resource_id'] ?? NULL;
      if (!is_string($archive_path) || trim($archive_path) === ''
        || !is_string($expected_sha256) || !preg_match('/^[a-f0-9]{64}$/D', $expected_sha256)
        || !is_string($expected_plan_hash) || !preg_match('/^[a-f0-9]{64}$/D', $expected_plan_hash)
        || !is_string($resource_id) || $resource_id === '') {
        throw new \InvalidArgumentException('module_conversion_generation_identity_invalid');
      }
      if (isset($body['decisions']) && !is_array($body['decisions'])) {
        throw new \InvalidArgumentException('module_conversion_decisions_invalid');
      }
      $inventory = $this->archiveInspector->inspectArchive($archive_path);
      if (!hash_equals($expected_sha256, (string) ($inventory['archive']['sha256'] ?? ''))) {
        throw new \InvalidArgumentException('module_conversion_archive_hash_mismatch');
      }
      $plan = $this->planService->buildPlan($inventory, $body['decisions'] ?? []);
      if (!hash_equals($expected_plan_hash, $plan['plan_hash'])) {
        throw new \InvalidArgumentException('module_conversion_plan_hash_mismatch');
      }
      $resources = $plan['resources'];
      $resource = NULL;
      foreach ($resources as $candidate) {
        if ($candidate['resource_id'] === $resource_id) {
          $resource = $candidate;
          break;
        }
      }
      if ($resource === NULL) {
        throw new \OutOfBoundsException('module_conversion_generation_resource_not_found');
      }
      $seed = $body['seed'] ?? hexdec(substr(hash('sha256', $expected_sha256 . ':' . $resource_id), 0, 7));
      if (!is_int($seed) || $seed < 0 || $seed > 2147483647) {
        throw new \InvalidArgumentException('module_conversion_generation_seed_invalid');
      }
      $analysis = $this->gapAnalysis->analyzeResource($resource);
      if (!$analysis['proposal_available']) {
        throw new ModuleConversionReadException('module_conversion_definition_generation_unavailable', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_conversion_definition_generation_unavailable',
          'pointer' => '/resource_id',
          'message' => 'This resource requires manual review or room generation; no definition proposal is available.',
          'context' => ['resource_id' => $resource_id, 'generation_path' => $analysis['generation_path']],
        ]], 422);
      }
      return new JsonResponse([
        'data' => $this->gapAnalysis->generateDefinitionProposal($resource, $seed),
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Stored module conversion releases.
   */
  public function releases(Request $request): JsonResponse {
    try {
      $limit = (int) $request->query->get('limit', 100);
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-releases-v1',
          'releases' => $this->releaseService->listCampaignSourceSummaries($limit),
          'campaign_sources' => $this->releaseService->listPublishedCampaignSources(),
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Validate a pinned import using the same coverage gate as publication.
   */
  public function releaseCoverage(string $release_id): JsonResponse {
    try {
      return new JsonResponse(['data' => $this->releaseService->sceneCoverageReport($release_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Validate one release across source-object completeness and native outputs.
   */
  public function releaseValidation(string $release_id, Request $request): JsonResponse {
    try {
      $profile = $request->query->get('profile');
      $dungeon_id = trim((string) $request->query->get('dungeon_id', ''));
      $version_id = trim((string) $request->query->get('version_id', ''));
      $options = ['profile' => is_string($profile) ? $profile : NULL];
      if ($dungeon_id !== '' && $version_id !== '') {
        $options['manifest'] = ['dungeon_id' => $dungeon_id, 'version_id' => $version_id];
      }
      return new JsonResponse(['data' => $this->releaseService->validateConversion($release_id, $options)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Persist immutable native receipts for one release.
   */
  public function registerReceipts(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $receipts = $body['receipts'] ?? NULL;
      if (!is_array($receipts) || !array_is_list($receipts) || $receipts === []) {
        throw new ModuleConversionReadException('module_release_receipts_required', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_release_receipts_required',
          'pointer' => '/receipts',
          'message' => 'receipts must be a non-empty array.',
          'context' => [],
        ]], 422);
      }
      $release = $this->releaseService->registerNativeReceipts($release_id, $receipts, (int) $this->currentUser()->id());
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-release-receipts-v1',
          'release' => $release,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Attach one separately reviewed canonical version to a release resource.
   */
  public function bindDefinition(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      return new JsonResponse(['data' => $this->releaseService->bindReviewedDefinition(
        $release_id,
        $body,
        (int) $this->currentUser()->id(),
      )]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Persist one reviewed actor placement/categorization decision.
   */
  public function registerActorPlacementReview(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      return new JsonResponse(['data' => $this->releaseService->registerActorPlacementReview(
        $release_id,
        $body,
        (int) $this->currentUser()->id(),
      )]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Persist one verified launch manifest for a release.
   */
  public function publishRelease(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $manifest = $body['manifest'] ?? NULL;
      if (!is_array($manifest) || array_is_list($manifest)) {
        throw new ModuleConversionReadException('module_release_manifest_invalid', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_release_manifest_invalid',
          'pointer' => '/manifest',
          'message' => 'manifest must be a JSON object.',
          'context' => [],
        ]], 422);
      }
      $release = $this->releaseService->registerPublishedManifest($release_id, $manifest, (int) $this->currentUser()->id());
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-release-publish-v1',
          'release' => $release,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Persist one execution-step update for a release resource.
   */
  public function registerExecutionStep(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $step = $body['step'] ?? NULL;
      if (!is_array($step) || array_is_list($step)) {
        throw new ModuleConversionReadException('module_release_execution_step_invalid', [[
          'scope' => 'module_conversion',
          'severity' => 'error',
          'code' => 'module_release_execution_step_invalid',
          'pointer' => '/step',
          'message' => 'step must be a JSON object.',
          'context' => [],
        ]], 422);
      }
      $release = $this->releaseService->registerExecutionStep($release_id, $step, (int) $this->currentUser()->id());
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-release-execution-v1',
          'release' => $release,
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Execute deterministic plan commands for a release.
   */
  public function runExecution(string $release_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $result = $this->releaseService->executePlannedCommands($release_id, $body, (int) $this->currentUser()->id());
      return new JsonResponse([
        'data' => [
          'schema_version' => 'module-manager-release-execution-run-v1',
          'release' => $result['release'],
          'run' => $result['run'],
        ],
      ]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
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
   * Map failures to stable API responses.
   */
  private function errorResponse(\Throwable $exception): JsonResponse {
    $code = $exception->getMessage() ?: 'module_manager_error';
    $status = match (TRUE) {
      $exception instanceof ModuleConversionReadException => $exception->httpStatus(),
      $exception instanceof \JsonException, $exception instanceof \InvalidArgumentException => 400,
      $exception instanceof \OutOfBoundsException => 404,
      default => 500,
    };
    $error = [
      'code' => $code,
      'message' => str_replace('_', ' ', strtok($code, ':') ?: 'module_manager_error'),
    ];
    if ($exception instanceof DungeonEditorFindingsInterface) {
      $error['findings'] = $exception->getFindings();
    }
    if ($status >= 500) {
      $this->getLogger('dungeoncrawler_content')->error('Module manager request failed: @code @message', [
        '@code' => $code,
        '@message' => $exception->getMessage(),
      ]);
    }
    return new JsonResponse(['error' => $error], $status);
  }

  /**
   * @param array<string,mixed> $plan
   *
   * @return array{count:int,authoring_review_count:int,by_generation_path:array<string,int>,sample:array<int,array<string,mixed>>}
   */
  private function collectGenerationGaps(array $plan): array {
    $generationGapCounts = [];
    $generationReviewCount = 0;
    $generationGapSamples = [];
    $generationSampleCounts = [];
    foreach ((array) ($plan['resources'] ?? []) as $resource) {
      if (!is_array($resource)) {
        continue;
      }
      $analysis = $this->gapAnalysis->analyzeResource($resource);
      if ((array) ($analysis['unresolved_gaps'] ?? []) === []) {
        continue;
      }
      $path = (string) ($analysis['generation_path'] ?? 'unknown');
      $generationGapCounts[$path] = ($generationGapCounts[$path] ?? 0) + 1;
      if ((bool) ($analysis['requires_review'] ?? FALSE)) {
        $generationReviewCount++;
      }
      $sampleKey = $path . ':' . ((bool) ($analysis['requires_review'] ?? FALSE) ? 'authoring' : 'reference');
      $generationSampleCounts[$sampleKey] = ($generationSampleCounts[$sampleKey] ?? 0) + 1;
      if ($generationSampleCounts[$sampleKey] <= 5) {
        $generationGapSamples[] = $analysis;
      }
    }
    return [
      'count' => array_sum($generationGapCounts),
      'authoring_review_count' => $generationReviewCount,
      'by_generation_path' => $generationGapCounts,
      'sample' => $generationGapSamples,
    ];
  }

  private function moduleStateAnalysisFromInventory(array $inventory): array {
    $summary = is_array($inventory['resource_summary'] ?? NULL) ? $inventory['resource_summary'] : [];
    $byDisposition = is_array($summary['by_disposition'] ?? NULL) ? $summary['by_disposition'] : [];
    $findings = is_array($inventory['findings'] ?? NULL) ? $inventory['findings'] : [];
    $errorCount = 0;
    foreach ($findings as $finding) {
      if (strtolower((string) ($finding['severity'] ?? 'error')) !== 'warning') {
        $errorCount++;
      }
    }
    $isPublishable = ((int) ($byDisposition['unsupported'] ?? 0) === 0)
      && ((int) ($byDisposition['requires_authoring'] ?? 0) === 0)
      && $errorCount === 0;
    return $this->moduleStateAnalysis(
      $inventory,
      ['is_publishable' => $isPublishable],
      ['count' => 0, 'authoring_review_count' => 0, 'by_generation_path' => [], 'sample' => []],
    );
  }

  /**
   * Match a module manifest to an existing canonical or working storyline.
   *
   * @param array<string,mixed> $manifest
   *
   * @return array<string,mixed>|null
   */
  private function matchingStoryline(array $manifest): ?array {
    if ($this->storylineMatches === NULL) {
      $matches = [];
      foreach ($this->storylineManager->listTemplates() as $template) {
        $template_id = trim((string) ($template['template_id'] ?? ''));
        $name = trim((string) ($template['name'] ?? ''));
        if ($name !== '' && $template_id !== '') {
          $matches[] = [
            'name' => $name,
            'type' => 'published',
            'storyline_id' => $template_id,
            'edit_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
              'query' => ['template_id' => $template_id],
            ])->toString(),
          ];
        }
      }
      foreach ($this->storylineDrafts->listDrafts() as $draft) {
        $draft_id = trim((string) ($draft['draft_id'] ?? ''));
        $name = trim((string) ($draft['title'] ?? ''));
        if ($name !== '' && $draft_id !== '') {
          $matches[] = [
            'name' => $name,
            'type' => 'draft',
            'draft_id' => $draft_id,
            'edit_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
              'query' => ['draft_id' => $draft_id],
            ])->toString(),
          ];
        }
      }
      $this->storylineMatches = $matches;
    }
    $module_labels = array_filter([
      trim((string) ($manifest['title'] ?? '')),
      trim((string) ($manifest['id'] ?? '')),
    ]);
    foreach ($module_labels as $module_label) {
      $module_tokens = $this->storylineMatchTokens($module_label);
      if ($module_tokens === []) {
        continue;
      }
      foreach ($this->storylineMatches as $storyline) {
        $storyline_tokens = $this->storylineMatchTokens((string) ($storyline['name'] ?? ''));
        $overlap = array_intersect($module_tokens, $storyline_tokens);
        $required = min(3, max(2, count($module_tokens)));
        if (count($overlap) >= $required
          || ($module_tokens === $storyline_tokens)
          || (implode(' ', $module_tokens) !== '' && str_contains(implode(' ', $storyline_tokens), implode(' ', $module_tokens)))) {
          return $storyline + ['match_method' => 'normalized_title'];
        }
      }
    }
    return NULL;
  }

  /**
   * @return array<int,string>
   */
  private function storylineMatchTokens(string $value): array {
    $normalized = strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', $value));
    $stopwords = ['a', 'an', 'and', 'the', 'of', 'in', 'to', 'module', 'foundry', 'pf2e', 'dnd5e'];
    $tokens = array_values(array_filter(
      explode(' ', $normalized),
      static fn(string $token): bool => $token !== '' && !in_array($token, $stopwords, TRUE),
    ));
    sort($tokens);
    return array_values(array_unique($tokens));
  }

  private function moduleStateAnalysis(array $inventory, array $plan, array $generationGaps): array {
    $summary = is_array($inventory['resource_summary'] ?? NULL) ? $inventory['resource_summary'] : [];
    $byType = is_array($summary['by_type'] ?? NULL) ? $summary['by_type'] : [];
    $byDisposition = is_array($summary['by_disposition'] ?? NULL) ? $summary['by_disposition'] : [];
    $bySourceCollection = is_array($summary['by_source_collection'] ?? NULL) ? $summary['by_source_collection'] : [];
    $findings = is_array($inventory['findings'] ?? NULL) ? $inventory['findings'] : [];

    $total = max(1, (int) ($summary['total'] ?? 0));
    $dungeonCount = (int) (($byType['adventure'] ?? 0));
    $roomCount = (int) (($byType['scene'] ?? 0));
    $actorCount = (int) (($byType['actor'] ?? 0));
    $itemCount = (int) (($byType['item'] ?? 0) + ($byType['embedded_item'] ?? 0));
    $journalQuestCount = (int) (($byType['journal'] ?? 0) + ($byType['journal_page'] ?? 0));
    $sourceRandomTableCount = (int) (($byType['rolltable'] ?? 0) + ($byType['rolltable_result'] ?? 0));
    $sourceCardsCount = (int) (($bySourceCollection['adventure.cards'] ?? 0));
    $sourceCombatsCount = (int) (($bySourceCollection['adventure.combats'] ?? 0));
    $sourceMacrosCount = (int) (($bySourceCollection['adventure.macros'] ?? 0));
    $sourcePlaylistsCount = (int) (($bySourceCollection['adventure.playlists'] ?? 0));
    $unsupported = (int) ($byDisposition['unsupported'] ?? 0);
    $requiresAuthoring = (int) ($byDisposition['requires_authoring'] ?? 0);
    $referenceOnly = (int) ($byDisposition['reference_only'] ?? 0);
    $gapCount = (int) ($generationGaps['count'] ?? 0);
    $authoringReviewCount = (int) ($generationGaps['authoring_review_count'] ?? 0);
    $isPublishable = (bool) ($plan['is_publishable'] ?? FALSE);

    $errorCount = 0;
    $warningCount = 0;
    foreach ($findings as $finding) {
      $severity = strtolower((string) ($finding['severity'] ?? 'error'));
      if ($severity === 'warning') {
        $warningCount++;
      }
      else {
        $errorCount++;
      }
    }

    $score = 100;
    $score -= min(35, (int) round(($unsupported / $total) * 90));
    $score -= min(25, (int) round(($requiresAuthoring / $total) * 60));
    $score -= min(20, (int) round(($gapCount / $total) * 45));
    $score -= min(15, ($errorCount * 6) + ($warningCount * 2));
    if (!$isPublishable) {
      $score -= 10;
    }
    if ($roomCount === 0) {
      $score -= 20;
    }
    if ($dungeonCount === 0) {
      $score -= 10;
    }
    $score = max(0, min(100, $score));

    $grade = match (TRUE) {
      $score >= 85 => 'A',
      $score >= 70 => 'B',
      $score >= 55 => 'C',
      $score >= 40 => 'D',
      default => 'F',
    };

    $state = 'ready_for_validation';
    $summaryText = 'Mostly coherent Forseti object inventory with manageable adaptation gaps.';
    if ($roomCount > 0
      && $sourceRandomTableCount >= max(20, $roomCount * 2)
      && $journalQuestCount <= max(3, (int) ceil($roomCount * 0.5))) {
      $state = 'gm_toolkit_compendium';
      $summaryText = 'Primarily a toolkit/compendium: heavy random-table payload with limited narrative structure.';
    }
    elseif ($unsupported > 0 || $score < 40) {
      $state = 'high_adaptation_required';
      $summaryText = 'Conversion can proceed, but this module is structurally incomplete for direct play without substantial authoring.';
    }
    elseif ($requiresAuthoring > (int) floor($total * 0.35) || $authoringReviewCount > (int) floor($total * 0.25)) {
      $state = 'adaptation_required';
      $summaryText = 'Playable baseline is possible, but significant manual authoring and review are still required.';
    }

    $recommendations = [];
    if ($state === 'gm_toolkit_compendium') {
      $recommendations[] = 'Treat source scenes and journals as prompts; author explicit dungeon/room narrative beats and encounter chains.';
      $recommendations[] = 'Prioritize actor placement review and quest objective scaffolding before publication validation.';
    }
    if ($unsupported > 0 || $requiresAuthoring > 0) {
      $recommendations[] = 'Resolve unsupported and requires_authoring resources first to improve release readiness score.';
    }
    if ($sourceCombatsCount > 0) {
      $recommendations[] = 'Run combat-object analysis and map Foundry combat records into encounter/storyline structures before publication.';
    }
    if ($sourceCardsCount > 0 || $sourceMacrosCount > 0 || $sourcePlaylistsCount > 0) {
      $recommendations[] = 'Keep cards/macros/playlists visible as known unsupported gaps and run GM reclassification analysis where valid.';
    }
    if ($gapCount > 0) {
      $recommendations[] = 'Use generation-gap samples to create reviewed original definitions and bind them to this release.';
    }
    if ($recommendations === []) {
      $recommendations[] = 'Run full conversion validation to verify publication gates for the selected profile.';
    }

    $inventoryRows = [
      [
        'label' => 'Dungeons',
        'foundry_object' => 'adventure',
        'foundry_count' => $dungeonCount,
        'forseti_object' => 'dungeon',
        'forseti_count' => $dungeonCount,
        'note' => 'Adventure roots convert into Forseti dungeon records.',
      ],
      [
        'label' => 'Rooms',
        'foundry_object' => 'scene',
        'foundry_count' => $roomCount,
        'forseti_object' => 'room',
        'forseti_count' => $roomCount,
        'note' => 'Foundry scenes are treated as source inputs for Forseti rooms.',
      ],
      [
        'label' => 'Actors',
        'foundry_object' => 'actor',
        'foundry_count' => $actorCount,
        'forseti_object' => 'actor',
        'forseti_count' => $actorCount,
        'note' => 'Actor definitions/placements require review before publish gates.',
      ],
      [
        'label' => 'Items',
        'foundry_object' => 'item + embedded_item',
        'foundry_count' => $itemCount,
        'forseti_object' => 'item',
        'forseti_count' => $itemCount,
        'note' => 'Embedded and top-level Foundry items map into Forseti item inventory.',
      ],
      [
        'label' => 'Journal / Quest Items',
        'foundry_object' => 'journal + journal_page',
        'foundry_count' => $journalQuestCount,
        'forseti_object' => 'journal_quest_item',
        'forseti_count' => $journalQuestCount,
        'note' => 'Narrative/journal source objects map to Forseti journal/quest inventory.',
      ],
      [
        'label' => 'Random Tables',
        'foundry_object' => 'rolltable + rolltable_result',
        'foundry_count' => $sourceRandomTableCount,
        'forseti_object' => 'n/a',
        'forseti_count' => 0,
        'note' => 'No direct Forseti runtime object; treated as source reference content.',
      ],
      [
        'label' => 'Folders',
        'foundry_object' => 'folder',
        'foundry_count' => (int) ($byType['folder'] ?? 0),
        'forseti_object' => 'n/a',
        'forseti_count' => 0,
        'note' => 'Source organization metadata only; no direct Forseti runtime object.',
      ],
    ];
    $missingRows = array_values(array_filter($inventoryRows, static fn(array $row): bool => (int) ($row['foundry_count'] ?? 0) > (int) ($row['forseti_count'] ?? 0)));
    $knownGaps = [];
    if ($sourceCombatsCount > 0) {
      $knownGaps[] = [
        'family' => 'combats',
        'count' => $sourceCombatsCount,
        'status' => 'analysis_required',
        'visibility' => 'known_gap_visible',
        'fit_hint' => 'Map into canonical encounter/storyline authorities; do not ingest as raw Foundry combat records.',
        'gm_analysis_hint' => 'Review initiative/participants/turn flow and translate into encounter setup plus storyline triggers.',
      ];
    }
    if ($sourceCardsCount > 0) {
      $knownGaps[] = [
        'family' => 'cards',
        'count' => $sourceCardsCount,
        'status' => 'unsupported',
        'visibility' => 'known_gap_visible',
        'fit_hint' => 'No direct cards runtime object in Forseti.',
        'gm_analysis_hint' => 'Assess reclassification into dynamic generation tables, item prompts, or storyline facts.',
      ];
    }
    if ($sourceMacrosCount > 0) {
      $knownGaps[] = [
        'family' => 'macros',
        'count' => $sourceMacrosCount,
        'status' => 'unsupported',
        'visibility' => 'known_gap_visible',
        'fit_hint' => 'Arbitrary imported script execution is not supported.',
        'gm_analysis_hint' => 'Translate safe intent into approved coordinator actions and GM workflow tasks.',
      ];
    }
    if ($sourcePlaylistsCount > 0) {
      $knownGaps[] = [
        'family' => 'playlists',
        'count' => $sourcePlaylistsCount,
        'status' => 'unsupported',
        'visibility' => 'known_gap_visible',
        'fit_hint' => 'No dedicated playlist import target in current runtime.',
        'gm_analysis_hint' => 'Treat as ambience metadata and map to scene/narration context where useful.',
      ];
    }
    $wizardSteps = [
      [
        'step' => 'intake_inspection',
        'mode' => 'automatic',
        'status' => 'required',
        'description' => 'Inspect archive and build deterministic conversion plan.',
      ],
      [
        'step' => 'auto_conversion_validation',
        'mode' => 'gm_validation',
        'status' => 'required',
        'description' => 'Validate auto-converted resources and record execution/receipt evidence.',
      ],
      [
        'step' => 'combat_family_analysis',
        'mode' => 'gm_analysis',
        'status' => $sourceCombatsCount > 0 ? 'required' : 'not_applicable',
        'description' => 'Analyze Foundry combat objects for encounter/storyline translation.',
      ],
      [
        'step' => 'unsupported_family_review',
        'mode' => 'gm_analysis',
        'status' => ($sourceCardsCount + $sourceMacrosCount + $sourcePlaylistsCount) > 0 ? 'required' : 'not_applicable',
        'description' => 'Keep unsupported families visible and reclassify where valid.',
      ],
    ];

    return [
      'schema_version' => 'module-manager-state-analysis-v1',
      'score' => $score,
      'grade' => $grade,
      'state' => $state,
      'summary' => $summaryText,
      'counts' => [
        'resources_total' => (int) ($summary['total'] ?? 0),
        'dungeons' => $dungeonCount,
        'rooms' => $roomCount,
        'actors' => $actorCount,
        'items' => $itemCount,
        'journal_quest_items' => $journalQuestCount,
        'unsupported' => $unsupported,
        'requires_authoring' => $requiresAuthoring,
        'reference_only' => $referenceOnly,
        'generation_gaps' => $gapCount,
        'authoring_review_gaps' => $authoringReviewCount,
        'inventory_errors' => $errorCount,
        'inventory_warnings' => $warningCount,
        'source_random_tables' => $sourceRandomTableCount,
        'source_cards' => $sourceCardsCount,
        'source_combats' => $sourceCombatsCount,
        'source_macros' => $sourceMacrosCount,
        'source_playlists' => $sourcePlaylistsCount,
      ],
      'signals' => [
        'room_density_pct' => round(($roomCount / $total) * 100, 1),
        'quest_density_pct' => round(($journalQuestCount / $total) * 100, 1),
        'authoring_pressure_pct' => round((($requiresAuthoring + $unsupported) / $total) * 100, 1),
      ],
      'object_inventory' => [
        'rows' => $inventoryRows,
        'missing_or_non_direct_rows' => $missingRows,
      ],
      'known_gaps' => $knownGaps,
      'wizard_steps' => $wizardSteps,
      'publishable' => $isPublishable,
      'recommendations' => $recommendations,
    ];
  }

}
