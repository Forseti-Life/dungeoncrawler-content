<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;

/**
 * Maps allowed DG-019 scope decisions onto existing district copy paths.
 *
 * The adapter is a narrow policy gate: it delegates shared and promoted
 * districts to PublishedDistrictCopyService and campaign-private generation
 * to ForestCaveDistrictProvisioner. It never writes storage directly and
 * never publishes or promotes storage itself; allowed promotion outcomes are
 * returned as publication-required routes for the existing shared publishing
 * path to execute.
 */
final class DistrictPromotionCopyAdapter {

  public const PATH_PUBLISHED_DISTRICT_COPY = 'published_district_copy';
  public const PATH_FOREST_CAVE_DISTRICT_PROVISIONER = 'forest_cave_district_provisioner';

  public function __construct(
    private readonly DistrictPromotionCopyPolicy $policy,
    private readonly PublishedDistrictCopyService $copies,
    private readonly ForestCaveDistrictProvisionerInterface $provisioner,
  ) {}

  /**
   * Maps a canonical source scope to its owning copy path.
   */
  public function pathForScope(string $source_scope): string {
    return match ($source_scope) {
      DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED,
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED => self::PATH_PUBLISHED_DISTRICT_COPY,
      DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE => self::PATH_FOREST_CAVE_DISTRICT_PROVISIONER,
      default => throw new \InvalidArgumentException('district_promotion_copy_scope_invalid'),
    };
  }

  /**
   * Enforces copy policy and dispatches allowed outcomes to the copy owners.
   *
   * Context keys:
   * - package: published copy package when the document is a receipt wrapper.
   * - timestamp: copy timestamp for the published copy path.
   * - generated_surface: compiled surface for generated copy authority.
   * - request: forest cave provision request for the campaign-private path.
   *
   * @param array<string, mixed> $document
   *   Receipt wrapper/document or copy package classified by DG-019 policy.
   * @param int $target_campaign_id
   *   Campaign receiving the copy.
   * @param array<string, mixed> $context
   *   Path-specific adapter inputs.
   *
   * @return array{allowed:bool,path:?string,decision:array<string,mixed>,result:?array<string,mixed>}
   *   Policy decision plus delegated result. Denied decisions are returned
   *   without invoking either copy owner.
   */
  public function copyIntoCampaign(array $document, int $target_campaign_id, array $context = []): array {
    $decision = $this->policy->decideCopy($document, $target_campaign_id);
    if (!$decision['allowed']) {
      return [
        'allowed' => FALSE,
        'path' => NULL,
        'decision' => $decision,
        'result' => NULL,
      ];
    }

    $path = $decision['scope'] === DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE
      && ($decision['generated'] ?? FALSE) !== TRUE
      ? self::PATH_PUBLISHED_DISTRICT_COPY
      : $this->pathForScope($decision['scope']);
    $result = match ($path) {
      self::PATH_PUBLISHED_DISTRICT_COPY => $this->copyPublishedDistrict($document, $decision, $target_campaign_id, $context),
      self::PATH_FOREST_CAVE_DISTRICT_PROVISIONER => $this->provisionCampaignPrivateDistrict($target_campaign_id, $context),
      default => throw new \InvalidArgumentException('district_promotion_copy_path_invalid'),
    };

    return [
      'allowed' => TRUE,
      'path' => $path,
      'decision' => $decision,
      'result' => $result,
    ];
  }

  /**
   * Routes an allowed promotion without publishing or mutating storage.
   *
   * Allowed campaign-private promotions become promoted_generated and must be
   * republished through the normal shared package path by the caller.
   *
   * @param array<string, mixed> $document
   *   Receipt wrapper/document or copy package classified by DG-019 policy.
   * @param int $promoting_campaign_id
   *   Campaign attempting promotion.
   *
   * @return array{allowed:bool,path:?string,requires_publication:bool,decision:array<string,mixed>,result:null}
   *   Promotion route metadata; no service is invoked.
   */
  public function promotionRoute(array $document, int $promoting_campaign_id): array {
    $decision = $this->policy->decidePromotion($document, $promoting_campaign_id);
    if (!$decision['allowed']) {
      return [
        'allowed' => FALSE,
        'path' => NULL,
        'requires_publication' => FALSE,
        'decision' => $decision,
        'result' => NULL,
      ];
    }

    return [
      'allowed' => TRUE,
      'path' => self::PATH_PUBLISHED_DISTRICT_COPY,
      'requires_publication' => TRUE,
      'decision' => $decision,
      'result' => NULL,
    ];
  }

  /**
   * Copies a shared or promoted package through PublishedDistrictCopyService.
   *
   * @param array<string, mixed> $document
   *   Policy-approved source document.
   * @param array<string, mixed> $decision
   *   Policy copy decision.
   * @param int $target_campaign_id
   *   Campaign receiving the copy.
   * @param array<string, mixed> $context
   *   Adapter context.
   *
   * @return array<string, mixed>
   *   PublishedDistrictCopyService copy result.
   */
  private function copyPublishedDistrict(array $document, array $decision, int $target_campaign_id, array $context): array {
    $package = $context['package'] ?? NULL;
    if ($package === NULL
      && ($document['schema_version'] ?? NULL) === PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION) {
      $package = $document;
    }
    if (!is_array($package) || $package === [] || array_is_list($package)) {
      throw new \RuntimeException('district_copy_published_package_required');
    }

    $package_decision = $this->policy->decideCopy($package, $target_campaign_id);
    if (!$package_decision['allowed']) {
      throw new \RuntimeException('district_copy_package_scope_denied');
    }
    if ($package_decision['scope'] !== $decision['scope']) {
      throw new \RuntimeException('district_copy_package_scope_mismatch');
    }

    $timestamp = $context['timestamp'] ?? time();
    if (!is_int($timestamp) || $timestamp <= 0) {
      throw new \InvalidArgumentException('district_copy_timestamp_invalid');
    }
    $generated_surface = $context['generated_surface'] ?? NULL;
    if ($generated_surface !== NULL && (!is_array($generated_surface) || array_is_list($generated_surface))) {
      throw new \InvalidArgumentException('district_copy_generated_surface_invalid');
    }

    $runtime_dungeon_id = $this->copies->runtimeDistrictId($package, $target_campaign_id);
    return $this->copies->copyIntoCampaign(
      $target_campaign_id,
      $runtime_dungeon_id,
      $package,
      $timestamp,
      $generated_surface,
    );
  }

  /**
   * Provisions a campaign-private generated district for its owning campaign.
   *
   * @param int $target_campaign_id
   *   Campaign receiving the provisioned district.
   * @param array<string, mixed> $context
   *   Adapter context.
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

    return [
      'runtime_dungeon_id' => $this->provisioner->provision($request),
    ];
  }

}
