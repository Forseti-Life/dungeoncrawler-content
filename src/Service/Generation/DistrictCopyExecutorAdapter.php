<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;

/**
 * Dispatches allowed DG-026a source-scope routes to existing copy owners.
 *
 * This adapter never writes storage directly and never publishes or promotes
 * districts. Allowed copy routes are delegated to PublishedDistrictCopyService
 * for shared/promoted packages or ForestCaveDistrictProvisioner for
 * campaign-private generated districts. Promotion routes remain metadata-only
 * publication-required outcomes.
 */
final class DistrictCopyExecutorAdapter {

  public const SCHEMA_VERSION = 'district-copy-executor-result-v1';
  public const PATH_PUBLISHED_DISTRICT_COPY = 'published_district_copy';
  public const PATH_FOREST_CAVE_DISTRICT_PROVISIONER = 'forest_cave_district_provisioner';

  public function __construct(
    private readonly DistrictSourceScopeRouter $router,
    private readonly ?PublishedDistrictCopyService $copies = NULL,
    private readonly ?ForestCaveDistrictProvisionerInterface $provisioner = NULL,
  ) {}

  /**
   * Routes a document and dispatches an allowed copy outcome.
   *
   * @param array<string, mixed> $document
   *   Receipt wrapper/document or copy package classified by DG-019 policy.
   * @param string $action
   *   One of publish, copy, or promote.
   * @param int|null $campaign_id
   *   Target campaign for copy/promote actions.
   * @param array<string, mixed> $context
   *   Dispatch context keys: package, timestamp, generated_surface, request.
   *
   * @return array<string, mixed>
   *   Executor result wrapping the router route and delegated owner result.
   */
  public function execute(
    array $document,
    string $action = DistrictSourceScopeRouter::ACTION_COPY,
    ?int $campaign_id = NULL,
    array $context = [],
  ): array {
    return $this->executeRoute(
      $this->router->route($document, $action, $campaign_id),
      $document,
      $context,
    );
  }

  /**
   * Dispatches a precomputed DG-026a route without writing storage directly.
   *
   * @param array<string, mixed> $route
   *   Route document returned by DistrictSourceScopeRouter.
   * @param array<string, mixed> $document
   *   Original source document or package.
   * @param array<string, mixed> $context
   *   Dispatch context keys: package, timestamp, generated_surface, request.
   *
   * @return array<string, mixed>
   *   Executor result; denied, invalid, publish, and promote routes are
   *   returned without invoking either copy owner.
   */
  public function executeRoute(array $route, array $document, array $context = []): array {
    $result = [
      'schema_version' => self::SCHEMA_VERSION,
      'valid' => FALSE,
      'errors' => [],
      'allowed' => FALSE,
      'action' => is_string($route['action'] ?? NULL) ? $route['action'] : NULL,
      'executor' => is_string($route['executor'] ?? NULL) ? $route['executor'] : NULL,
      'source_scope' => is_string($route['source_scope'] ?? NULL) ? $route['source_scope'] : NULL,
      'target_campaign_id' => is_int($route['target_campaign_id'] ?? NULL) ? $route['target_campaign_id'] : NULL,
      'reason' => is_string($route['reason'] ?? NULL) ? $route['reason'] : NULL,
      'requires_publication' => (bool) ($route['requires_publication'] ?? FALSE),
      'path' => NULL,
      'dispatched' => FALSE,
      'result' => NULL,
      'route' => $route,
    ];

    if (($route['schema_version'] ?? NULL) !== DistrictSourceScopeRouter::SCHEMA_VERSION) {
      $result['errors'] = ['district_source_scope_route_invalid'];
      return $result;
    }

    $result['valid'] = (bool) ($route['valid'] ?? FALSE);
    $result['errors'] = array_values(array_filter(
      (array) ($route['errors'] ?? []),
      'is_string',
    ));
    $result['allowed'] = (bool) ($route['allowed'] ?? FALSE);
    if (!in_array($result['action'], DistrictSourceScopeRouter::ACTIONS, TRUE)) {
      $result['valid'] = FALSE;
      $result['allowed'] = FALSE;
      $result['errors'] = ['district_source_scope_action_invalid'];
      return $result;
    }
    if (!$result['valid'] || !$result['allowed']
      || !in_array($result['executor'], DistrictSourceScopeRouter::EXECUTORS, TRUE)) {
      return $result;
    }

    if ($result['action'] === DistrictSourceScopeRouter::ACTION_PROMOTE) {
      $result['path'] = self::PATH_PUBLISHED_DISTRICT_COPY;
      $result['requires_publication'] = TRUE;
      return $result;
    }
    if ($result['action'] !== DistrictSourceScopeRouter::ACTION_COPY) {
      return $result;
    }

    $target_campaign_id = $result['target_campaign_id'];
    if (!is_int($target_campaign_id) || $target_campaign_id <= 0) {
      $result['valid'] = FALSE;
      $result['allowed'] = FALSE;
      $result['errors'] = ['district_promotion_target_campaign_invalid'];
      return $result;
    }

    if ($result['executor'] === DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED) {
      $result['path'] = self::PATH_FOREST_CAVE_DISTRICT_PROVISIONER;
      $result['dispatched'] = TRUE;
      $result['result'] = $this->provisionCampaignPrivateDistrict($target_campaign_id, $context);
      return $result;
    }

    $result['path'] = self::PATH_PUBLISHED_DISTRICT_COPY;
    $result['dispatched'] = TRUE;
    $result['result'] = $this->copyPublishedDistrict(
      $document,
      $result['executor'],
      $target_campaign_id,
      $context,
    );
    return $result;
  }

  /**
   * Copies a shared or promoted package through PublishedDistrictCopyService.
   *
   * @param array<string, mixed> $document
   *   Routed source document.
   * @param string $executor
   *   Routed executor enum value.
   * @param int $target_campaign_id
   *   Campaign receiving the copy.
   * @param array<string, mixed> $context
   *   Dispatch context.
   *
   * @return array<string, mixed>
   *   PublishedDistrictCopyService copy result.
   */
  private function copyPublishedDistrict(
    array $document,
    string $executor,
    int $target_campaign_id,
    array $context,
  ): array {
    $package = $context['package'] ?? NULL;
    if ($package === NULL
      && ($document['schema_version'] ?? NULL) === PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION) {
      $package = $document;
    }
    if (!is_array($package) || $package === [] || array_is_list($package)) {
      throw new \RuntimeException('district_copy_published_package_required');
    }

    $package_route = $this->router->route(
      $package,
      DistrictSourceScopeRouter::ACTION_COPY,
      $target_campaign_id,
    );
    if (!$package_route['valid']) {
      $error = (string) (($package_route['errors'] ?? [])[0] ?? 'district_copy_package_scope_invalid');
      throw new \RuntimeException($error);
    }
    if (!$package_route['allowed']) {
      throw new \RuntimeException('district_copy_package_scope_denied');
    }
    if ($package_route['executor'] !== $executor) {
      throw new \RuntimeException('district_copy_package_scope_mismatch');
    }

    if ($this->copies === NULL) {
      throw new \RuntimeException('district_copy_service_unavailable');
    }
    $timestamp = $context['timestamp'] ?? time();
    if (!is_int($timestamp) || $timestamp <= 0) {
      throw new \InvalidArgumentException('district_copy_timestamp_invalid');
    }
    $generated_surface = $context['generated_surface'] ?? NULL;
    if ($generated_surface !== NULL
      && (!is_array($generated_surface) || array_is_list($generated_surface))) {
      throw new \InvalidArgumentException('district_copy_generated_surface_invalid');
    }

    $runtime_dungeon_id = $this->copies->runtimeDistrictId($package, $target_campaign_id);
    $transaction_runner = $context['transaction_runner'] ?? NULL;
    if ($transaction_runner !== NULL && !is_callable($transaction_runner)) {
      throw new \InvalidArgumentException('district_copy_transaction_runner_invalid');
    }
    return $this->copies->copyIntoCampaign(
      $target_campaign_id,
      $runtime_dungeon_id,
      $package,
      $timestamp,
      $generated_surface,
      $transaction_runner !== NULL ? \Closure::fromCallable($transaction_runner) : NULL,
    );
  }

  /**
   * Provisions a campaign-private generated district for its owning campaign.
   *
   * @param int $target_campaign_id
   *   Campaign receiving the provisioned district.
   * @param array<string, mixed> $context
   *   Dispatch context containing a provisioner-compatible request.
   *
   * @return array<string, mixed>
   *   Provisioned runtime district identity.
   */
  private function provisionCampaignPrivateDistrict(int $target_campaign_id, array $context): array {
    $request = $context['request'] ?? NULL;
    if (!is_array($request) || $request === [] || array_is_list($request)) {
      throw new \RuntimeException('district_copy_private_request_required');
    }
    if (($request['campaign_id'] ?? NULL) !== $target_campaign_id) {
      throw new \RuntimeException('district_copy_private_request_campaign_mismatch');
    }
    if (array_key_exists('source_scope', $request)
      && $request['source_scope'] !== DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE) {
      throw new \RuntimeException('district_copy_private_request_scope_mismatch');
    }

    if ($this->provisioner === NULL) {
      throw new \RuntimeException('forest_cave_district_provisioner_unavailable');
    }

    // Prefer already-published canonical district packages for this tuple.
    // Campaign-private generation is the fallback only when no canonical
    // package exists yet for world/level/district.
    if ($this->copies !== NULL) {
      $world_id = trim((string) ($request['world_id'] ?? ''));
      $level_id = $request['level_id'] ?? NULL;
      $district_h3 = strtolower(trim((string) ($request['district_h3'] ?? '')));
      if ($world_id !== '' && is_int($level_id) && preg_match('/^[0-9a-f]{15}$/D', $district_h3)) {
        $package = $this->copies->loadPublishedByTuple($world_id, $level_id, $district_h3);
        if (is_array($package)) {
          $runtime_dungeon_id = $this->copies->runtimeDistrictId($package, $target_campaign_id);
          $copied = $this->copies->copyIntoCampaign(
            $target_campaign_id,
            $runtime_dungeon_id,
            $package,
            time(),
          );
          return [
            'runtime_dungeon_id' => (string) ($copied['runtime_dungeon_id'] ?? $runtime_dungeon_id),
            'reused_canonical' => TRUE,
            'source_version_id' => (string) ($package['source_version_id'] ?? ''),
          ];
        }
      }
    }

    return [
      'runtime_dungeon_id' => $this->provisioner->provision($request),
      'reused_canonical' => FALSE,
    ];
  }

}
