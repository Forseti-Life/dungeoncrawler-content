<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Builds the read-only preview/read model for district generation.
 *
 * The coordinator resolves the immutable district identity, profile, region,
 * elevation readiness, parent layer, seed domains, blockers, and dungeon
 * decision receipt without writing to any table, queue, or artifact store.
 * Draft creation and publication remain the exclusive responsibility of
 * DungeonEditorService.
 */
final class DistrictGenerationCoordinator {

  public const RECEIPT_SCHEMA_VERSION = 'district-generation-receipt-v1';
  public const ELEVATION_PROFILE_SCHEMA_VERSION = 'district-elevation-profile-v1';
  public const PREVIEW_VALIDATOR_VERSION = 'district-generation-preview-v1';
  public const DUNGEON_DECISION_BASIS = 'district_generation_preview_profile_default';

  public const DEFAULT_WORLD_ID = 'Forseti';
  public const DEFAULT_LEVEL_ID = 0;
  public const MIN_LEVEL_ID = -1000;
  public const MAX_LEVEL_ID = 1000;
  public const MAX_SEED = 2147483647;

  public const SOURCE_SCOPE_SHARED_AUTHORED = 'shared_authored';
  public const SOURCE_SCOPE_CAMPAIGN_PRIVATE = 'campaign_private';
  public const SOURCE_SCOPE_PROMOTED_GENERATED = 'promoted_generated';

  public const SOURCE_SCOPES = [
    self::SOURCE_SCOPE_SHARED_AUTHORED,
    self::SOURCE_SCOPE_CAMPAIGN_PRIVATE,
    self::SOURCE_SCOPE_PROMOTED_GENERATED,
  ];

  public const DEFAULT_SOURCE_SCOPE = self::SOURCE_SCOPE_CAMPAIGN_PRIVATE;

  public const SEED_DOMAINS = [
    'district',
    'region',
    'layout',
    'dungeon',
    'population',
  ];

  public const DUNGEON_DECISION_REQUIRED = 'required';
  public const DUNGEON_DECISION_OPTIONAL = 'optional';
  public const DUNGEON_DECISION_NONE = 'none';

  public const DECISION_REQUIRED = self::DUNGEON_DECISION_REQUIRED;
  public const DECISION_OPTIONAL = self::DUNGEON_DECISION_OPTIONAL;
  public const DECISION_NONE = self::DUNGEON_DECISION_NONE;

  public const BLOCKER_REGION_MISSING = 'region_missing';
  public const BLOCKER_ELEVATION_PENDING = 'elevation_pending';
  public const BLOCKER_ELEVATION_PARTIAL = 'elevation_partial';
  public const BLOCKER_ELEVATION_FAILED = 'elevation_failed';

  public function __construct(
    private GeographicRegionResolver $regionResolver,
    private ElevationCacheRepository $elevationCache,
    private ?ElevationJobLedger $elevationJobs = NULL,
    private ?DistrictGenerationReceiptRepository $receipts = NULL,
  ) {}

  /**
   * Idempotently creates or resumes the persisted generation job receipt.
   *
   * The preview contract remains the sole source of identity, policy, source
   * versions, and readiness. Volatile elevation job progress fields are
   * excluded from persisted immutable provenance so the same logical job
   * resumes while conflicting policy requests fail.
   *
   * @param array<string, mixed> $request
   *   Generation request accepted by preview().
   *
   * @return array<string, mixed>
   *   Stored receipt wrapper with receipt_key, request_hash, receipt_hash,
   *   created flag, timestamps, and receipt document.
   */
  public function createOrResume(array $request): array {
    return $this->receiptRepository()->createOrResume($this->receiptRequest($request));
  }

  /**
   * Creates a new persisted generation job receipt.
   *
   * @param array<string, mixed> $request
   *   Generation request accepted by preview().
   *
   * @return array<string, mixed>
   *   Stored receipt wrapper.
   */
  public function create(array $request): array {
    return $this->receiptRepository()->create($this->receiptRequest($request));
  }

  /**
   * Resumes an existing persisted generation job receipt.
   *
   * @param array<string, mixed> $request
   *   Generation request accepted by preview().
   *
   * @return array<string, mixed>
   *   Stored receipt wrapper.
   */
  public function resume(array $request): array {
    return $this->receiptRepository()->resume($this->receiptRequest($request));
  }

  /**
   * Captures stable profile, region, and elevation readiness tokens.
   *
   * @param array<string, mixed> $preview
   *   Result of preview() (or a receipt document for convenience).
   *
   * @return array<string, mixed>
   *   Stable readiness tokens suitable for immutable provenance metadata.
   */
  public function readinessTokens(array $preview): array {
    $receipt = isset($preview['receipt']) && is_array($preview['receipt'])
      ? $preview['receipt']
      : $preview;
    $metadata = is_array($receipt['metadata'] ?? NULL) ? $receipt['metadata'] : [];
    $provenance = is_array($metadata['provenance'] ?? NULL) ? $metadata['provenance'] : [];
    $source_versions = is_array($receipt['source_versions'] ?? NULL) ? $receipt['source_versions'] : [];
    $elevation_state = is_array($receipt['elevation_state'] ?? NULL) ? $receipt['elevation_state'] : [];
    $region = is_array($provenance['region'] ?? NULL) ? $provenance['region'] : NULL;

    return [
      'profile' => [
        'profile_id' => $receipt['profile_id'] ?? NULL,
        'catalog_version' => $metadata['catalog_version'] ?? NULL,
        'dungeon_type' => $provenance['dungeon_type'] ?? NULL,
        'layout_algorithm' => $provenance['layout_algorithm'] ?? NULL,
      ],
      'region' => [
        'h3_r8' => $receipt['h3_r8'] ?? NULL,
        'status' => $region === NULL ? 'missing' : 'resolved',
        'region_code' => $region['region_code'] ?? NULL,
        'source_version' => $source_versions['geographic_region'] ?? NULL,
      ],
      'elevation' => [
        'source_version' => $source_versions['district_elevation_profile'] ?? NULL,
        'job_request_hash' => $source_versions['elevation_job_request'] ?? NULL,
        'total_cells' => $elevation_state['total_cells'] ?? NULL,
      ],
    ];
  }

  /**
   * Builds the canonical persisted receipt request from a preview request.
   *
   * @param array<string, mixed> $request
   *   Generation request accepted by preview().
   *
   * @return array<string, mixed>
   *   Canonical receipt request with stable immutable provenance and captured
   *   readiness tokens.
   */
  private function receiptRequest(array $request): array {
    $preview = $this->preview($request);
    $receipt = $preview['receipt'];
    $provenance = $receipt['metadata']['provenance'] ?? NULL;
    if (is_array($provenance)) {
      $job = $provenance['elevation_job'] ?? NULL;
      if (is_array($job)) {
        $provenance['elevation_job'] = [
          'job_key' => (string) ($job['job_key'] ?? ''),
          'created' => (int) ($job['created'] ?? 0),
        ];
      }
      $provenance['readiness_tokens'] = $this->readinessTokens($preview);
      $receipt['metadata']['provenance'] = $provenance;
    }
    return $receipt;
  }

  /**
   * Returns the receipt repository or throws when not configured.
   */
  private function receiptRepository(): DistrictGenerationReceiptRepository {
    if ($this->receipts === NULL) {
      throw new \RuntimeException('district_generation_receipt_repository_unavailable');
    }
    return $this->receipts;
  }

  /**
   * Returns a deterministic, schema-valid preview receipt plus read model.
   *
   * Accepted request keys:
   * - profile_id (or theme/profile): canonical profile ID or alias.
   * - h3_r10: district resolution 10 cell, or h3_origin with latitude/longitude.
   * - h3_r8: optional expected parent region cell for consistency checks.
   * - world_id, level_id, campaign_id, map_context_id, source_scope, seed.
   *
   * @param array<string, mixed> $request
   *   Generation preview request.
   *
   * @return array<string, mixed>
   *   `receipt` conforming to district_generation_receipt.schema.json and
   *   resolved preview fields (`region`, `profile`, `elevation`, `seed`,
   *   `seed_domains`, `parent_layer`, `source_scope`, `dungeon_decision`,
   *   `blockers`, `readiness`).
   */
  public function preview(array $request): array {
    $world_id = $this->resolveWorldId($request);
    $level_id = $this->resolveLevelId($request);
    $campaign_id = $this->resolveCampaignId($request);
    $source_scope = $this->resolveSourceScope($request, $campaign_id);
    $map_context_id = $this->resolveMapContextId($request);
    $profile = $this->resolveProfile($request);
    $profile_id = (string) $profile['profile_id'];

    $identity = $this->resolveIdentity($request);
    $h3_anchor_r14 = $identity['h3_anchor_r14'];
    $h3_r10 = $identity['h3_r10'];
    $h3_r8 = $identity['h3_r8'];
    $origin = $identity['h3_origin'];

    $district_id = $this->districtId($world_id, $level_id, $h3_r10);
    $seed = $this->resolveSeed($request, $world_id, $level_id, $h3_r10, $profile_id, $source_scope, $campaign_id);
    $seed_domains = $this->seedDomains($seed);

    $region = $this->resolveRegion($h3_r8);
    $elevation = $this->resolveElevationState($campaign_id, $world_id, $level_id, $h3_r10, $h3_anchor_r14);

    $blockers = [];
    if ($region === NULL) {
      $blockers[] = self::BLOCKER_REGION_MISSING;
    }
    $elevation_status = (string) $elevation['state']['status'];
    if ($elevation_status === 'failed') {
      $blockers[] = self::BLOCKER_ELEVATION_FAILED;
    }
    elseif ($elevation_status === 'partial') {
      $blockers[] = self::BLOCKER_ELEVATION_PARTIAL;
    }
    elseif ($elevation_status !== 'ready') {
      $blockers[] = self::BLOCKER_ELEVATION_PENDING;
    }

    $dungeon_decision = $this->dungeonDecision($profile, $profile_id, $source_scope, $world_id, $level_id, $region, $elevation_status);
    $catalog_version = $this->catalogVersion();
    $source_versions = $this->sourceVersions($region, $elevation['job'], $catalog_version);
    $parent_layer = $this->parentLayer($world_id, $level_id, $map_context_id, $h3_anchor_r14, $h3_r10, $h3_r8, $origin);
    $metadata = $this->metadata(
      $world_id,
      $level_id,
      $map_context_id,
      $profile,
      $profile_id,
      $source_scope,
      $origin,
      $region,
      $parent_layer,
      $dungeon_decision,
      $source_versions,
      $seed,
      $elevation['job'],
      $h3_r10,
      $catalog_version,
    );

    $receipt = [
      'schema_version' => self::RECEIPT_SCHEMA_VERSION,
      'district_id' => $district_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'profile_id' => $profile_id,
      'h3_r8' => $h3_r8,
      'h3_r10' => $h3_r10,
      'seed_domains' => $seed_domains,
      'source_versions' => $source_versions,
      'elevation_state' => $elevation['state'],
      'child_artifacts' => [],
      'metadata' => $metadata,
    ];
    if ($campaign_id !== NULL) {
      $receipt['campaign_id'] = (string) $campaign_id;
    }
    $receipt_errors = $this->receiptConsistencyErrors($receipt);

    $validation = [
      'status' => $receipt_errors === [] ? 'passed' : 'failed',
      'valid' => $receipt_errors === [],
      'errors' => $receipt_errors,
      'warnings' => [],
      'validator_version' => self::PREVIEW_VALIDATOR_VERSION,
    ];

    $readiness = $this->readiness($blockers, $validation['valid'], $elevation_status);
    $receipt['validation'] = $validation;
    $receipt['readiness'] = $readiness;

    return [
      'receipt' => $receipt,
      'preview' => [
        'district_id' => $district_id,
        'world_id' => $world_id,
        'level_id' => $level_id,
        'campaign_id' => $campaign_id,
        'profile_id' => $profile_id,
        'profile' => $profile,
        'h3_r8' => $h3_r8,
        'h3_r10' => $h3_r10,
        'h3_anchor_r14' => $h3_anchor_r14,
        'h3_origin' => $origin,
        'region' => $region,
        'elevation' => $elevation['state'],
        'elevation_cache_counts' => $elevation['cache_counts'],
        'elevation_job' => $this->jobSummary($elevation['job']),
        'seed' => $seed,
        'seed_domains' => $seed_domains,
        'source_scope' => $source_scope,
        'source_versions' => $source_versions,
        'parent_layer' => $parent_layer,
        'dungeon_decision' => $dungeon_decision,
        'blockers' => $blockers,
        'readiness' => $readiness,
        'validation' => $validation,
        'metadata' => $metadata,
      ],
    ];
  }

  /**
   * Resolves the canonical profile registry entry for a request.
   *
   * @return array<string, mixed>
   *   Canonical profile data.
   */
  public function resolveProfile(array $request): array {
    $candidate = $request['profile_id'] ?? $request['profile'] ?? $request['theme'] ?? NULL;
    if (is_array($candidate)) {
      $candidate = $candidate['profile_id'] ?? $candidate['theme'] ?? NULL;
    }
    if (!is_string($candidate) || trim($candidate) === '') {
      throw new \InvalidArgumentException('district_generation_profile_required');
    }
    return DistrictProfileRegistry::resolve($candidate);
  }

  /**
   * Resolves R10/R14/R8 identity and origin from request coordinates.
   *
   * @return array{h3_anchor_r14:string,h3_r10:string,h3_r8:string,h3_origin:array{latitude:float,longitude:float}}
   *   Normalized district identity.
   */
  public function resolveIdentity(array $request): array {
    $has_cell = array_key_exists('h3_r10', $request) && $request['h3_r10'] !== NULL;
    $has_origin = array_key_exists('h3_origin', $request) && $request['h3_origin'] !== NULL;
    if (!$has_cell && !$has_origin) {
      throw new \InvalidArgumentException('district_generation_location_required');
    }

    $requested_r10 = NULL;
    if ($has_cell) {
      $raw = $request['h3_r10'];
      if (!is_string($raw) || trim($raw) === '') {
        throw new \InvalidArgumentException('district_generation_h3_r10_invalid');
      }
      $requested_r10 = strtolower(trim($raw));
      $this->assertResolution($requested_r10, H3SpatialHelper::DISTRICT_RESOLUTION, 'district_generation_h3_r10_invalid');
    }

    if ($has_origin) {
      $origin = $this->parseOrigin($request['h3_origin']);
      $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
      $parent = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
      if ($requested_r10 !== NULL && $parent !== $requested_r10) {
        throw new \DomainException('district_cell_center_parent_mismatch');
      }
      $h3_r10 = $requested_r10 ?? $parent;
    }
    else {
      $h3_r10 = (string) $requested_r10;
      $origin = H3SpatialHelper::h3CellCenter($h3_r10);
      $origin = [
        'latitude' => (float) $origin['latitude'],
        'longitude' => (float) $origin['longitude'],
      ];
      $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
      if (H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION) !== $h3_r10) {
        throw new \DomainException('district_cell_center_parent_mismatch');
      }
    }

    $h3_r8 = H3SpatialHelper::h3CellParent($h3_r10, 8);
    $this->assertResolution($h3_r8, 8, 'district_generation_h3_r8_invalid');

    if (array_key_exists('h3_r8', $request) && $request['h3_r8'] !== NULL) {
      $raw_r8 = $request['h3_r8'];
      if (!is_string($raw_r8) || trim($raw_r8) === '') {
        throw new \InvalidArgumentException('district_generation_h3_r8_invalid');
      }
      $expected_r8 = strtolower(trim($raw_r8));
      $this->assertResolution($expected_r8, 8, 'district_generation_h3_r8_invalid');
      if ($expected_r8 !== $h3_r8) {
        throw new \InvalidArgumentException('district_generation_h3_r8_mismatch');
      }
    }

    return [
      'h3_anchor_r14' => $anchor,
      'h3_r10' => $h3_r10,
      'h3_r8' => $h3_r8,
      'h3_origin' => $origin,
    ];
  }

  /**
   * Resolves the geographic R8 region row, or NULL when unresolved.
   *
   * @return array<string, mixed>|NULL
   *   Resolved region row keyed without modification, or NULL.
   */
  public function resolveRegion(string $h3_r8): ?array {
    $regions = $this->regionResolver->resolveH8Regions();
    $cell = strtolower($h3_r8);
    $region = $regions[$cell] ?? $regions[$h3_r8] ?? NULL;
    return is_array($region) ? $region : NULL;
  }

  /**
   * Resolves cached elevation readiness and job status without writes.
   *
   * @return array{state:array<string,mixed>,job:array<string,mixed>|NULL,cache_counts:array{fresh:int,stale:int,missing:int,total:int}}
   *   Schema-ready elevation state, optional job ledger row, and cache counts.
   */
  public function resolveElevationState(?int $campaign_id, string $world_id, int $level_id, string $h3_r10, string $h3_anchor_r14): array {
    $cells = H3SpatialHelper::districtTacticalCells($h3_anchor_r14);
    $total = count($cells);
    $fresh = 0;
    $stale = 0;
    $missing = 0;
    $values = [];
    $first = NULL;
    foreach ($cells as $cell) {
      $entry = $this->elevationCache->read((string) $cell);
      $state = $this->elevationCache->classify($entry);
      if ($state === ElevationCacheRepository::STATE_FRESH) {
        $fresh++;
        $values[] = (float) $entry['elevation_meters'];
        if ($first === NULL) {
          $first = $entry;
        }
      }
      elseif ($state === ElevationCacheRepository::STATE_STALE) {
        $stale++;
      }
      else {
        $missing++;
      }
    }

    $job = NULL;
    if ($campaign_id !== NULL && $this->elevationJobs !== NULL) {
      $job = $this->elevationJobs->status($campaign_id, $world_id, $level_id, $h3_r10);
    }
    $job_status = is_array($job) ? (string) ($job['status'] ?? '') : NULL;

    if ($total > 0 && $fresh === $total) {
      $status = 'ready';
    }
    elseif ($job_status === ElevationJobLedger::STATUS_FAILED) {
      $status = 'failed';
    }
    elseif ($fresh > 0) {
      $status = 'partial';
    }
    else {
      $status = 'pending';
    }

    $errors = [];
    if ($status === 'failed') {
      $last_error = is_array($job) && is_string($job['last_error'] ?? NULL) ? trim($job['last_error']) : '';
      $errors[] = $last_error !== '' ? mb_substr($last_error, 0, 512) : 'elevation_job_failed';
    }

    $state = [
      'status' => $status,
      'source_version' => self::ELEVATION_PROFILE_SCHEMA_VERSION,
      'prefilled_cells' => $fresh,
      'total_cells' => $total,
      'confidence' => $total > 0 ? round($fresh / $total, 6) : 0.0,
    ];
    if (is_array($first)) {
      if (is_string($first['dataset'] ?? NULL) && trim($first['dataset']) !== '') {
        $state['source_dataset'] = trim($first['dataset']);
      }
      if (is_int($first['resolution_meters'] ?? NULL) || is_float($first['resolution_meters'] ?? NULL)) {
        $state['resolution_meters'] = (float) $first['resolution_meters'];
      }
      if (is_string($first['vertical_datum'] ?? NULL) && trim($first['vertical_datum']) !== '') {
        $state['vertical_datum'] = trim($first['vertical_datum']);
      }
      elseif (array_key_exists('vertical_datum', $first) && $first['vertical_datum'] === NULL) {
        $state['vertical_datum'] = NULL;
      }
      if ($values !== []) {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);
        $median = $count % 2 === 0 ? ($values[$middle - 1] + $values[$middle]) / 2 : $values[$middle];
        $state['baseline_meters'] = round((float) $median, 3);
      }
    }
    if (array_key_exists('fetched_at', (array) ($first ?? []))) {
      $fetched_at = $first['fetched_at'] ?? NULL;
      if (is_int($fetched_at) && $fetched_at > 0) {
        $state['updated_at'] = gmdate('Y-m-d\TH:i:s\Z', $fetched_at);
      }
    }
    if ($errors !== []) {
      $state['errors'] = $errors;
    }

    return [
      'state' => $state,
      'job' => $job,
      'cache_counts' => [
        'fresh' => $fresh,
        'stale' => $stale,
        'missing' => $missing,
        'total' => $total,
      ],
    ];
  }

  /**
   * Builds the deterministic dungeon decision receipt plus evidence.
   *
   * DG-020 owns the full dungeon-required policy. This preview receipt records
   * the current deterministic default (`required`) with its profile, scope,
   * region, and elevation evidence and never calls a model.
   *
   * @return array<string, mixed>
   *   Dungeon decision receipt.
   */
  public function dungeonDecision(
    array $profile,
    string $profile_id,
    string $source_scope,
    string $world_id,
    int $level_id,
    ?array $region,
    string $elevation_status,
  ): array {
    return [
      'decision' => self::DUNGEON_DECISION_REQUIRED,
      'required' => TRUE,
      'basis' => self::DUNGEON_DECISION_BASIS,
      'profile_id' => $profile_id,
      'dungeon_type' => (string) ($profile['dungeon_type'] ?? ''),
      'layout_algorithm' => (string) ($profile['layout_algorithm'] ?? ''),
      'evidence' => [
        'profile_id' => $profile_id,
        'canonical_theme' => (string) ($profile['canonical_theme'] ?? ''),
        'dungeon_type' => (string) ($profile['dungeon_type'] ?? ''),
        'layout_algorithm' => (string) ($profile['layout_algorithm'] ?? ''),
        'source_scope' => $source_scope,
        'world_id' => $world_id,
        'level_id' => $level_id,
        'region_code' => is_array($region) && is_string($region['region_code'] ?? NULL) ? $region['region_code'] : NULL,
        'elevation_status' => $elevation_status,
        'model_prompt_used' => FALSE,
      ],
    ];
  }

  /**
   * Builds deterministic domain seeds from one immutable district seed.
   *
   * @return array<string, string>
   *   Seed domains keyed by domain name.
   */
  public function seedDomains(int $seed): array {
    $domains = [];
    foreach (self::SEED_DOMAINS as $domain) {
      $domains[$domain] = $seed . ':' . $domain;
    }
    return $domains;
  }

  /**
   * Returns the deterministic district identity for world/level/R10.
   */
  public function districtId(string $world_id, int $level_id, string $h3_r10): string {
    $material = json_encode([$world_id, $level_id, strtolower($h3_r10)], JSON_THROW_ON_ERROR);
    return 'district-' . substr(hash('sha256', $material), 0, 24);
  }

  private function resolveWorldId(array $request): string {
    $raw = $request['world_id'] ?? self::DEFAULT_WORLD_ID;
    if (!is_string($raw) || trim($raw) === '' || trim($raw) !== $raw) {
      throw new \InvalidArgumentException('district_generation_world_id_invalid');
    }
    return $raw;
  }

  private function resolveLevelId(array $request): int {
    $raw = $request['level_id'] ?? self::DEFAULT_LEVEL_ID;
    if (!is_int($raw) || $raw < self::MIN_LEVEL_ID || $raw > self::MAX_LEVEL_ID) {
      throw new \InvalidArgumentException('district_generation_level_id_invalid');
    }
    return $raw;
  }

  private function resolveCampaignId(array $request): ?int {
    if (!array_key_exists('campaign_id', $request) || $request['campaign_id'] === NULL) {
      return NULL;
    }
    $raw = $request['campaign_id'];
    if (!is_int($raw) || $raw < 1) {
      throw new \InvalidArgumentException('district_generation_campaign_id_invalid');
    }
    return $raw;
  }

  private function resolveSourceScope(array $request, ?int $campaign_id): string {
    $scope = $request['source_scope'] ?? self::DEFAULT_SOURCE_SCOPE;
    if (!is_string($scope) || !in_array($scope, self::SOURCE_SCOPES, TRUE)) {
      throw new \InvalidArgumentException('district_generation_source_scope_invalid');
    }
    if ($scope === self::SOURCE_SCOPE_CAMPAIGN_PRIVATE && $campaign_id === NULL) {
      throw new \InvalidArgumentException('district_generation_campaign_private_requires_campaign_id');
    }
    return $scope;
  }

  private function resolveMapContextId(array $request): ?string {
    if (!array_key_exists('map_context_id', $request) || $request['map_context_id'] === NULL) {
      return NULL;
    }
    $raw = $request['map_context_id'];
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('district_generation_map_context_invalid');
    }
    $value = trim($raw);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $value)) {
      throw new \InvalidArgumentException('district_generation_map_context_invalid');
    }
    return $value;
  }

  private function resolveSeed(
    array $request,
    string $world_id,
    int $level_id,
    string $h3_r10,
    string $profile_id,
    string $source_scope,
    ?int $campaign_id,
  ): int {
    if (array_key_exists('seed', $request) && $request['seed'] !== NULL) {
      $raw = $request['seed'];
      if (!is_int($raw) || $raw < 0 || $raw > self::MAX_SEED) {
        throw new \InvalidArgumentException('district_generation_seed_invalid');
      }
      return $raw;
    }
    $material = json_encode([
      $world_id,
      $level_id,
      strtolower($h3_r10),
      $profile_id,
      $source_scope,
      $campaign_id,
    ], JSON_THROW_ON_ERROR);
    return (int) (hexdec(substr(hash('sha256', $material), 0, 8)) & 0x7FFFFFFF);
  }

  /**
   * Parses and validates an explicit h3_origin object.
   *
   * @return array{latitude:float,longitude:float}
   *   Validated coordinates.
   */
  private function parseOrigin(mixed $raw): array {
    if (!is_array($raw)) {
      throw new \InvalidArgumentException('district_generation_h3_origin_invalid');
    }
    $latitude = $raw['latitude'] ?? ($raw[0] ?? NULL);
    $longitude = $raw['longitude'] ?? ($raw[1] ?? NULL);
    if (!is_int($latitude) && !is_float($latitude) && !(is_string($latitude) && is_numeric($latitude))) {
      throw new \InvalidArgumentException('district_generation_h3_origin_invalid');
    }
    if (!is_int($longitude) && !is_float($longitude) && !(is_string($longitude) && is_numeric($longitude))) {
      throw new \InvalidArgumentException('district_generation_h3_origin_invalid');
    }
    $latitude = (float) $latitude;
    $longitude = (float) $longitude;
    if (!is_finite($latitude) || !is_finite($longitude) || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
      throw new \InvalidArgumentException('district_generation_h3_origin_invalid');
    }
    return [
      'latitude' => $latitude,
      'longitude' => $longitude,
    ];
  }

  private function assertResolution(string $cell, int $resolution, string $error_code): void {
    if (!preg_match('/^[0-9a-f]{15}$/D', $cell)) {
      throw new \InvalidArgumentException($error_code);
    }
    try {
      $actual = H3SpatialHelper::h3CellResolution($cell);
    }
    catch (\Throwable) {
      throw new \InvalidArgumentException($error_code);
    }
    if ($actual !== $resolution) {
      throw new \InvalidArgumentException($error_code);
    }
  }

  private function sourceVersions(?array $region, ?array $job, string $catalog_version): array {
    $region_source = 'unresolved';
    if (is_array($region)) {
      $region_source = sprintf(
        'resolver:%s:%s:%s',
        (string) ($region['source_dataset'] ?? 'unknown'),
        (string) ($region['source_resolution'] ?? 'unknown'),
        (string) ($region['source_priority'] ?? 'unknown'),
      );
      $region_source = mb_substr($region_source, 0, 512);
    }

    $versions = [
      'district_generation_receipt' => self::RECEIPT_SCHEMA_VERSION,
      'district_profile_catalog' => $catalog_version,
      'geographic_region' => $region_source,
      'district_elevation_profile' => self::ELEVATION_PROFILE_SCHEMA_VERSION,
    ];
    if (is_array($job) && is_string($job['request_hash'] ?? NULL) && trim($job['request_hash']) !== '') {
      $versions['elevation_job_request'] = mb_substr(trim($job['request_hash']), 0, 512);
    }
    return $versions;
  }

  private function catalogVersion(): string {
    $material = json_encode([
      DistrictProfileRegistry::PROFILE_IDS,
      DistrictProfileRegistry::ALIASES,
      DistrictProfileRegistry::DUNGEON_TYPE_BY_PROFILE,
      DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE,
      DistrictProfileRegistry::profiles(),
    ], JSON_THROW_ON_ERROR);
    return hash('sha256', $material);
  }

  private function parentLayer(
    string $world_id,
    int $level_id,
    ?string $map_context_id,
    string $h3_anchor_r14,
    string $h3_r10,
    string $h3_r8,
    array $origin,
  ): array {
    $layer = [
      'world_id' => $world_id,
      'level_id' => $level_id,
      'h3_r8' => $h3_r8,
      'h3_r10' => $h3_r10,
      'h3_anchor_r14' => $h3_anchor_r14,
      'h3_origin' => $origin,
    ];
    if ($map_context_id !== NULL) {
      $layer['map_context_id'] = $map_context_id;
    }
    return $layer;
  }

  private function metadata(
    string $world_id,
    int $level_id,
    ?string $map_context_id,
    array $profile,
    string $profile_id,
    string $source_scope,
    array $origin,
    ?array $region,
    array $parent_layer,
    array $dungeon_decision,
    array $source_versions,
    int $seed,
    ?array $job,
    string $h3_r10,
    string $catalog_version,
  ): array {
    $tags = array_values(array_unique([
      'generated',
      'district',
      'profile:' . $profile_id,
      'scope:' . $source_scope,
      'level:' . $level_id,
    ]));
    $metadata = [
      'tags' => $tags,
      'provenance' => [
        'coordinator' => self::PREVIEW_VALIDATOR_VERSION,
        'source_scope' => $source_scope,
        'profile_id' => $profile_id,
        'dungeon_type' => (string) ($profile['dungeon_type'] ?? ''),
        'layout_algorithm' => (string) ($profile['layout_algorithm'] ?? ''),
        'source_versions' => $source_versions,
        'region' => $region,
        'parent_layer' => $parent_layer,
        'dungeon_decision' => $dungeon_decision,
        'seed' => $seed,
        'elevation_job' => $this->jobSummary($job),
        'h3_r10' => $h3_r10,
      ],
      'catalog_version' => $catalog_version,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'ceiling_height_ft' => $level_id === 0 ? 1000 : 15,
      'h3_origin' => [
        'latitude' => (float) $origin['latitude'],
        'longitude' => (float) $origin['longitude'],
      ],
    ];
    if ($map_context_id !== NULL) {
      $metadata['map_context_id'] = $map_context_id;
    }
    return $metadata;
  }

  private function jobSummary(?array $job): ?array {
    if (!is_array($job)) {
      return NULL;
    }
    $last_error = is_string($job['last_error'] ?? NULL) && trim($job['last_error']) !== ''
      ? mb_substr(trim($job['last_error']), 0, 512)
      : NULL;
    $result_ref = is_string($job['result_ref'] ?? NULL) && trim($job['result_ref']) !== ''
      ? trim($job['result_ref'])
      : NULL;
    return [
      'job_key' => (string) ($job['job_key'] ?? ''),
      'status' => (string) ($job['status'] ?? ''),
      'attempts' => (int) ($job['attempts'] ?? 0),
      'last_error' => $last_error,
      'result_ref' => $result_ref,
      'created' => (int) ($job['created'] ?? 0),
      'updated' => (int) ($job['updated'] ?? 0),
    ];
  }

  /**
   * Asserts internal receipt consistency before exposing the preview.
   *
   * @return array<int, string>
   *   Consistency error codes; empty when valid.
   */
  private function receiptConsistencyErrors(array $receipt): array {
    $errors = [];
    if (!preg_match('/^88[0-9a-f]{13}$/D', (string) ($receipt['h3_r8'] ?? ''))) {
      $errors[] = 'receipt_h3_r8_invalid';
    }
    if (!preg_match('/^8a[0-9a-f]{13}$/D', (string) ($receipt['h3_r10'] ?? ''))) {
      $errors[] = 'receipt_h3_r10_invalid';
    }
    if (!is_array($receipt['seed_domains'] ?? NULL) || count($receipt['seed_domains']) < 1) {
      $errors[] = 'receipt_seed_domains_invalid';
    }
    if (!is_array($receipt['source_versions'] ?? NULL) || count($receipt['source_versions']) < 1) {
      $errors[] = 'receipt_source_versions_invalid';
    }
    if (!is_array($receipt['elevation_state'] ?? NULL)) {
      $errors[] = 'receipt_elevation_state_invalid';
    }
    if (!is_array($receipt['metadata'] ?? NULL) || !preg_match(DistrictProfileRegistry::CATALOG_VERSION_PATTERN, (string) ($receipt['metadata']['catalog_version'] ?? ''))) {
      $errors[] = 'receipt_metadata_invalid';
    }
    return $errors;
  }

  private function readiness(array $blockers, bool $valid, string $elevation_status): array {
    if (!$valid) {
      return [
        'status' => 'failed',
        'ready' => FALSE,
        'blockers' => $blockers === [] ? ['validation_failed'] : $blockers,
      ];
    }
    if ($blockers === []) {
      return [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => [],
      ];
    }

    $status = 'blocked';
    $next_action = 'resolve_blockers';
    if ($elevation_status === 'failed') {
      $status = 'failed';
      $next_action = 'retry_district_elevation';
    }
    elseif (in_array(self::BLOCKER_ELEVATION_PENDING, $blockers, TRUE) || in_array(self::BLOCKER_ELEVATION_PARTIAL, $blockers, TRUE)) {
      $status = 'pending';
      $next_action = 'fill_district_elevation';
    }
    elseif (in_array(self::BLOCKER_REGION_MISSING, $blockers, TRUE)) {
      $next_action = 'create_geographic_region';
    }
    else {
      $next_action = 'retry_district_elevation';
    }

    return [
      'status' => $status,
      'ready' => FALSE,
      'blockers' => $blockers,
      'next_action' => $next_action,
    ];
  }

}
