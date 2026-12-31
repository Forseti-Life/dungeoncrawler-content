<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Campaign-owned canonical district materialization and actor authority bridge.
 */
interface ForestCaveDistrictProvisionerInterface {

  /**
   * Builds a candidate against published neighbors, before campaign copying.
   *
   * The caller must hold the canonical generation lock until publication.
   *
   * @return array<string,mixed>
   *   Validated candidate snapshot, not yet published.
   */
  public function prepareCanonical(array $request): array;

  /**
   * Resolves or publishes the single canonical package for a district tuple.
   *
   * @return array<string,mixed>
   *   Trusted package for campaign copying.
   */
  public function ensureCanonical(array $request): array;

  /**
   * Ensure the campaign-scoped source snapshot needed by paired-stair validation.
   */
  public function ensureCampaignSourceManifest(array $request, array $package, ?int $created = NULL): void;

  /**
   * Persist the canonical generated district and its authoritative campaign copy.
   *
   * Return the runtime district ID. Implementations must be idempotent and
   * must not publish the district into the shared authored source library.
   */
  public function provision(array $request): string;

  /**
   * Populate through actor authority, or throw; retries must be idempotent.
   *
   * Require an explicit party level and the requested population rule. Derive
   * a stable per-district seed from the request's seed, campaign, world, level,
   * and R10 cell, persist the population target, and exclude protected paths,
   * obstacles and occupied cells. Missing eligible canonical content is
   * persisted as a warning and an empty population, not a generation failure.
   */
  public function populate(array $request, string $runtime_district_id): void;

  /**
   * Publish one already-copied private canonical paired stair through its owner.
   */
  public function linkStairs(int $campaign_id, string $upper_runtime_id, string $lower_runtime_id): void;

}
