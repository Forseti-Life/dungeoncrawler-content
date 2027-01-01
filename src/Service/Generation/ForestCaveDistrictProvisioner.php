<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;

/**
 * Materializes private generated canonical districts through the copy owner.
 */
final class ForestCaveDistrictProvisioner implements ForestCaveDistrictProvisionerInterface {

  /**
   * @var array<string,array<string,mixed>>
   */
  private array $canonicalPackageCache = [];

  public function __construct(
    private readonly Connection $database,
    private readonly PublishedDistrictCopyService $copies,
    private readonly ?DistrictPopulationInterface $population = NULL,
    private readonly ?ConnectorDefinitionService $connectors = NULL,
    private readonly ?DistrictElevationService $elevations = NULL,
    private readonly ?DistrictCompileValidationService $validator = NULL,
    private readonly ?LockBackendInterface $lock = NULL,
    private readonly ?ForestCaveCanonicalPublisher $publisher = NULL,
  ) {}

  public function ensureCanonical(array $request): array {
    if ($this->lock === NULL || $this->publisher === NULL) {
      throw new \RuntimeException('forest_cave_canonical_publisher_unavailable');
    }
    $world_id = trim((string) ($request['world_id'] ?? ''));
    $level_id = $request['level_id'] ?? NULL;
    $district_h3 = strtolower(trim((string) ($request['district_h3'] ?? '')));
    if ($world_id === '' || !is_int($level_id)
      || H3SpatialHelper::h3CellResolution($district_h3) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('forest_cave_canonical_identity_invalid');
    }
    $tuple_key = $this->canonicalTupleKey($world_id, $level_id, $district_h3);
    if (isset($this->canonicalPackageCache[$tuple_key])) {
      return $this->canonicalPackageCache[$tuple_key];
    }
    $lock_name = 'forest_cave.canonical.' . hash('sha256', json_encode(
      [$world_id, $level_id, $district_h3],
      JSON_THROW_ON_ERROR,
    ));
    if (!$this->lock->acquire($lock_name, 900.0)) {
      throw DistrictJobBusyException::fromToken(DistrictJobBusyException::QUEUE_TOKEN);
    }
    try {
      $package = $this->copies->loadPublishedByTuple($world_id, $level_id, $district_h3);
      if (is_array($package)) {
        if (!is_array($package['published'] ?? NULL)) {
          throw new \RuntimeException('forest_cave_published_canonical_package_invalid');
        }
        $ring = H3SpatialHelper::h3GridDisk($district_h3, 1);
        $boundary = $this->copies->publishedDistrictSurfaceCanon(
          $world_id,
          $level_id,
          array_values(array_slice($ring, 1)),
        );
        $this->assertMovementContract(['canonical' => $package['published']], $boundary);
        return $this->canonicalPackageCache[$tuple_key] = $package;
      }
      $snapshot = $this->prepareCanonical($request);
      return $this->canonicalPackageCache[$tuple_key] = $this->publisher->publish($snapshot);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  public function prepareCanonical(array $request): array {
    if ($this->database->inTransaction()) {
      throw new \LogicException('forest_cave_canonical_generation_inside_transaction');
    }
    if ($this->copies->loadPublishedByTuple(
      (string) $request['world_id'],
      (int) $request['level_id'],
      (string) $request['district_h3'],
    ) !== NULL) {
      throw new \RuntimeException('forest_cave_canonical_district_already_published');
    }
    $snapshot = $this->generate($request, $this->canonicalSourceId($request));
    $ring = H3SpatialHelper::h3GridDisk((string) $request['district_h3'], 1);
    $boundary = $this->copies->publishedDistrictSurfaceCanon(
      (string) $request['world_id'],
      (int) $request['level_id'],
      array_values(array_slice($ring, 1)),
    );
    $finalized = $this->finalizeElevationContract(
      $snapshot,
      $request,
      $boundary,
      $this->canonicalSourceId($request),
    );
    $this->assertMovementContract($finalized['snapshot'], $finalized['boundary']);
    return $finalized['snapshot'];
  }

  public function provision(array $request): string {
    $package = $this->ensureCanonical($request);
    $published_at = time();
    $transaction = $this->database->startTransaction();
    try {
      $this->ensureCampaignSourceManifest($request, $package, $published_at);
      $copy = $this->copies->copyIntoCampaign($request['campaign_id'], '', $package, $published_at);
      unset($transaction);
      return (string) $copy['runtime_dungeon_id'];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Stores copy-scoped request context while retaining canonical geometry.
   */
  public function ensureCampaignSourceManifest(array $request, array $package, ?int $created = NULL): void {
    $canonical = $package['published'] ?? NULL;
    $proposal = is_array($canonical) ? ($canonical['aggregate']['metadata']['forest_cave_proposal'] ?? NULL) : NULL;
    $source_id = is_array($canonical) ? trim((string) ($canonical['source']['dungeon_id'] ?? '')) : '';
    if (!is_array($canonical) || !is_array($proposal) || $source_id === '') {
      throw new \RuntimeException('forest_cave_campaign_source_manifest_invalid');
    }
    $metadata = $canonical['aggregate']['metadata'];
    $metadata['generated_campaign_id'] = (int) $request['campaign_id'];
    $canonical['aggregate']['metadata'] = $metadata;
    $snapshot = [
      'request' => $request,
      'proposal' => $proposal,
      'canonical' => $canonical,
    ];
    $payload = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $payload_hash = hash('sha256', $payload);
    $manifest_id = ForestCaveDistrictSourceManifest::id((int) $request['campaign_id'], $source_id);
    $existing = $this->database->select('dc_forest_cave_district_sources', 's')
      ->fields('s', ['campaign_id', 'payload_hash'])
      ->condition('source_id', $manifest_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($existing)) {
      if ((int) $existing['campaign_id'] !== (int) $request['campaign_id']
        || !hash_equals((string) $existing['payload_hash'], $payload_hash)) {
        throw new \RuntimeException('forest_cave_campaign_source_manifest_conflict');
      }
      return;
    }
    $this->database->insert('dc_forest_cave_district_sources')
      ->fields([
        'source_id' => $manifest_id,
        'campaign_id' => (int) $request['campaign_id'],
        'source_payload' => $payload,
        'payload_hash' => $payload_hash,
        'created' => $created ?? time(),
      ])
      ->execute();
  }

  public function linkStairs(int $campaign_id, string $upper_runtime_id, string $lower_runtime_id): void {
    if ($this->connectors === NULL) {
      throw new \RuntimeException('forest_cave_stair_authority_unavailable');
    }
    $this->connectors->saveCampaignCanonicalPairedStairs($campaign_id, $upper_runtime_id, $lower_runtime_id);
  }

  public function populate(array $request, string $runtime_district_id): void {
    if ($this->population === NULL) {
      throw new \RuntimeException('forest_cave_population_authority_unavailable');
    }
    $package = $this->canonicalPackageCache[$this->canonicalTupleKey(
      (string) $request['world_id'],
      (int) $request['level_id'],
      (string) $request['district_h3'],
    )] ?? $this->copies->loadPublishedByTuple(
      (string) $request['world_id'],
      (int) $request['level_id'],
      (string) $request['district_h3'],
    );
    $proposal = $package['published']['aggregate']['metadata']['forest_cave_proposal']
      ?? $this->canonicalPopulationProposal($package);
    $this->population->populate($request, $runtime_district_id, $proposal);
  }

  /**
   * Maps a published district surface into the canonical population layout.
   */
  private function canonicalPopulationProposal(array $package): array {
    $aggregate = $package['published']['aggregate'] ?? NULL;
    $metadata = is_array($aggregate['metadata'] ?? NULL) ? $aggregate['metadata'] : [];
    $surface = $metadata['compiled_surface'] ?? NULL;
    $profile = trim((string) ($metadata['theme'] ?? ''));
    if (!is_array($surface) || !is_array($surface['hexes'] ?? NULL) || $profile === '') {
      throw new \RuntimeException('forest_cave_canonical_population_contract_missing');
    }
    $cells = [];
    foreach ($surface['hexes'] as $hex) {
      if (!is_array($hex) || !is_string($hex['h3_index_res14'] ?? NULL)) {
        throw new \RuntimeException('forest_cave_canonical_population_cell_invalid');
      }
      $cells[] = [
        'h3_index' => $hex['h3_index_res14'],
        'passable' => DistrictCompileValidationService::hexIsPassable($hex),
        'terrain_type' => (string) ($hex['terrain_type'] ?? ''),
        'elevation_status' => 'ready',
        'elevation_ft' => $hex['elevation_ft'] ?? NULL,
      ];
    }
    $start = $metadata['district_start_location']['tactical_hex_id'] ?? NULL;
    if (!is_string($start) || $start === '') {
      throw new \RuntimeException('forest_cave_canonical_population_entry_missing');
    }
    $transitions = [];
    foreach ((array) ($metadata['vertical_transitions'] ?? []) as $transition) {
      if (!is_array($transition) || !is_array($transition['path_h3'] ?? NULL)) {
        throw new \RuntimeException('forest_cave_canonical_population_transition_invalid');
      }
      foreach ($transition['path_h3'] as $cell) {
        if (!is_string($cell) || $cell === '') {
          throw new \RuntimeException('forest_cave_canonical_population_transition_invalid');
        }
        $transitions[$cell] = TRUE;
      }
    }
    return [
      'profile' => $profile,
      'cells' => $cells,
      'entrance_cell' => $start,
      'transition_cells' => array_keys($transitions),
      'obstacles' => [],
      'stairs' => array_keys($transitions),
    ];
  }

  /**
   * Hard-fails provision when the compiled district cannot be traversed.
   *
   * @param array<string, mixed> $snapshot
   *   Generated or stored source snapshot.
   */
  private function assertMovementContract(array $snapshot, array $boundary): void {
    $published = is_array($snapshot['canonical'] ?? NULL) ? $snapshot['canonical'] : [];
    $aggregate = is_array($published['aggregate'] ?? NULL) ? $published['aggregate'] : [];
    $surface = $aggregate['metadata']['compiled_surface'] ?? NULL;
    if (!is_array($surface) || $surface === []) {
      throw new \RuntimeException('forest_cave_district_surface_missing');
    }
    $rooms = [];
    $group_room_id = NULL;
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (is_array($group) && (string) ($group['group_id'] ?? '') === (string) ($surface['entrance_group_id'] ?? '')) {
        $group_room_id = is_string($group['group_id'] ?? NULL) && $group['group_id'] !== ''
          ? $group['group_id']
          : (is_string($group['room_id'] ?? NULL) && $group['room_id'] !== '' ? $group['room_id'] : NULL);
        break;
      }
    }
    $hexes = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        continue;
      }
      $hexes[] = $hex;
    }
    if ($group_room_id === NULL || $hexes === []) {
      throw new \RuntimeException('forest_cave_district_surface_invalid');
    }
    $rooms[$group_room_id] = [
      'room_id' => $group_room_id,
      'room_type' => 'street',
      'hexes' => $hexes,
      'entry_ports' => $surface['entry_ports'] ?? [],
    ];
    $elevations = [];
    $passable = [];
    $locked = [];
    foreach ((array) ($boundary['hexes'] ?? []) as $h3 => $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException('forest_cave_canon_boundary_hex_invalid:' . $h3);
      }
      $elevations[$h3] = $hex['elevation_ft'] ?? NULL;
      $passable[$h3] = $hex['passable'] ?? NULL;
      $locked[$h3] = $hex['locked'] ?? FALSE;
    }
    $validator = $this->validator ?? new DistrictCompileValidationService();
    $receipt = $validator->validate($aggregate, $rooms, [
      'neighbor_r14_elevations' => $elevations,
      'neighbor_r14_passable' => $passable,
      'neighbor_r14_locked' => $locked,
    ]);
    if (empty($receipt['valid'])) {
      $codes = array_values(array_unique(array_map(
        static fn(array $blocker): string => (string) ($blocker['code'] ?? 'district_compile_invalid'),
        (array) ($receipt['blockers'] ?? []),
      )));
      throw new \RuntimeException('forest_cave_district_contract_failed:' . implode(',', $codes));
    }
  }

  private function canonicalSourceId(array $request): string {
    return 'fc-' . substr(hash('sha256', json_encode([
      $request['world_id'], $request['level_id'], $request['district_h3'],
    ], JSON_THROW_ON_ERROR)), 0, 60);
  }

  private function canonicalTupleKey(string $world_id, int $level_id, string $district_h3): string {
    return hash('sha256', json_encode([$world_id, $level_id, $district_h3], JSON_THROW_ON_ERROR));
  }

  /**
   * Reconcile the generated candidate to committed adjacent campaign canon.
   *
   * @return array{snapshot:array<string,mixed>,boundary:array<string,mixed>}
   */
  private function finalizeElevationContract(array $snapshot, array $request, array $boundary, string $source_id): array {
    $aggregate = $snapshot['canonical']['aggregate'] ?? NULL;
    $ground = $snapshot['ground'] ?? NULL;
    $surface_before = $aggregate['metadata']['compiled_surface'] ?? NULL;
    if (!is_array($aggregate) || !is_array($ground) || !is_array($surface_before)) {
      throw new \RuntimeException('forest_cave_candidate_surface_missing');
    }
    $contract_hash = $snapshot['canonicalization']['candidate_hash_after'] ?? NULL;
    if (is_string($contract_hash) && $contract_hash !== '') {
      $stored_recompile = DistrictSurfaceCompiler::compile(
        $aggregate,
        ['ground' => $ground],
        $source_id,
      );
      $actual_hash = hash('sha256', json_encode(
        $stored_recompile,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      ));
      if (!hash_equals($contract_hash, $actual_hash)) {
        throw new \RuntimeException('forest_cave_source_stale:' . $source_id);
      }
    }
    $candidate_hexes = [];
    $locked_cells = $this->lockedElevationCells($aggregate);
    foreach ((array) ($surface_before['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException('forest_cave_candidate_hex_invalid');
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)
        || !is_int($hex['elevation_ft'] ?? NULL)) {
        throw new \RuntimeException('forest_cave_candidate_hex_invalid');
      }
      $candidate_hexes[$h3] = $hex + [
        'passable' => DistrictCompileValidationService::hexIsPassable($hex),
        'locked' => strtolower((string) ($hex['terrain_type'] ?? '')) === 'stairs'
          || isset($locked_cells[$hex['q'] . ':' . $hex['r']]),
        'lock_kind' => strtolower((string) ($hex['terrain_type'] ?? '')) === 'stairs'
          ? 'stairs'
          : (isset($locked_cells[$hex['q'] . ':' . $hex['r']]) ? 'authored_override' : NULL),
      ];
    }
    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      (string) $request['district_h3'],
      $candidate_hexes,
      (array) ($boundary['hexes'] ?? []),
    );
    if (($plan['conflicts'] ?? []) !== []) {
      $first = $plan['conflicts'][0];
      throw new \RuntimeException(
        'forest_cave_elevation_reconcile_conflict:'
        . (string) ($first['code'] ?? 'unknown')
        . ':' . (string) ($first['candidate_h3'] ?? ''),
      );
    }

    $surface_after = $surface_before;
    if (($plan['changes'] ?? []) !== []) {
      $profile = is_array($aggregate['metadata']['district_elevation_profile'] ?? NULL)
        ? $aggregate['metadata']['district_elevation_profile']
        : [
            'schema_version' => 'district-elevation-profile-v1',
            'units' => 'meters_and_feet',
            'source' => 'candidate_canon_reconciliation',
          ];
      $profile_values = is_array($profile['r14_elevations'] ?? NULL)
        ? $profile['r14_elevations']
        : [];
      foreach ((array) $plan['changes'] as $h3 => $change) {
        $candidate_hex = $candidate_hexes[$h3] ?? NULL;
        if (!is_array($candidate_hex)
          || !is_int($change['q'] ?? NULL)
          || !is_int($change['r'] ?? NULL)
          || $candidate_hex['q'] !== $change['q']
          || $candidate_hex['r'] !== $change['r']
          || !is_int($change['to_ft'] ?? NULL)) {
          throw new \RuntimeException('forest_cave_elevation_reconcile_plan_invalid:' . $h3);
        }
        $profile_values[$change['q'] . ':' . $change['r']] = $change['to_ft'];
      }
      $profile['r14_elevations'] = $profile_values;
      $aggregate['metadata']['district_elevation_profile'] = $profile;
      $surface_after = DistrictSurfaceCompiler::compile(
        $aggregate,
        ['ground' => $ground],
        $source_id,
      );
      $aggregate['metadata']['compiled_surface'] = $surface_after;
    }
    $vertical_separation = $this->planVerticalElevationSeparation(
      $aggregate,
      $surface_after,
      $request,
    );
    if ($vertical_separation['changes'] !== []) {
      $profile = is_array($aggregate['metadata']['district_elevation_profile'] ?? NULL)
        ? $aggregate['metadata']['district_elevation_profile']
        : [
            'schema_version' => 'district-elevation-profile-v1',
            'units' => 'meters_and_feet',
            'source' => 'vertical_elevation_separation',
          ];
      $profile_values = is_array($profile['r14_elevations'] ?? NULL)
        ? $profile['r14_elevations']
        : [];
      foreach ($vertical_separation['changes'] as $h3 => $change) {
        $profile_values[$change['q'] . ':' . $change['r']] = $change['to_ft'];
      }
      $profile['r14_elevations'] = $profile_values;
      $aggregate['metadata']['district_elevation_profile'] = $profile;
      $surface_after = DistrictSurfaceCompiler::compile(
        $aggregate,
        ['ground' => $ground],
        $source_id,
      );
      $aggregate['metadata']['compiled_surface'] = $surface_after;
    }
    $snapshot['canonical']['aggregate'] = $aggregate;
    $snapshot['canonicalization'] = [
      'elevation_contract' => 'district-candidate-to-canon-v1',
      'candidate_r10' => $request['district_h3'],
      'canon_districts' => array_values(array_keys((array) ($boundary['districts'] ?? []))),
      'candidate_hash_before' => hash('sha256', json_encode(
        $surface_before,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      )),
      'candidate_hash_after' => hash('sha256', json_encode(
        $surface_after,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      )),
      'plan' => $plan,
      'vertical_separation' => $vertical_separation,
    ];
    return ['snapshot' => $snapshot, 'boundary' => $boundary];
  }

  /**
   * Require 5 ft of free vertical separation from every adjacent level.
   *
   * Canonical transition paths are exempt because their complementary
   * elevations identify the shared H14 stairs between levels.
   *
   * @return array<string,mixed>
   */
  private function planVerticalElevationSeparation(
    array $aggregate,
    array $candidate_surface,
    array $request,
  ): array {
    $level_id = (int) $request['level_id'];
    $candidate_ceiling_height = $aggregate['metadata']['ceiling_height_ft'] ?? ($level_id === 0 ? 1000 : 15);
    if (!is_int($candidate_ceiling_height) || $candidate_ceiling_height < 1) {
      throw new \RuntimeException('forest_cave_vertical_ceiling_height_invalid');
    }
    $candidate_hexes = [];
    foreach ((array) ($candidate_surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException('forest_cave_candidate_surface_hex_invalid');
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || !is_int($hex['elevation_ft'] ?? NULL)) {
        throw new \RuntimeException('forest_cave_candidate_surface_elevation_invalid');
      }
      $candidate_hexes[$h3] = $hex;
    }
    $transition_hexes = [];
    foreach ((array) ($aggregate['metadata']['vertical_transitions'] ?? []) as $transition) {
      if (!is_array($transition)) {
        continue;
      }
      foreach ((array) ($transition['path_h3'] ?? []) as $h3) {
        $transition_hexes[strtolower(trim((string) $h3))] = TRUE;
      }
    }
    $report = [
      'minimum_gap_ft' => 5,
      'candidate_level_id' => $level_id,
      'candidate_ceiling_height_ft' => $candidate_ceiling_height,
      'checked_levels' => [],
      'overlap_count' => 0,
      'transition_exemptions' => 0,
      'changes' => [],
    ];
    foreach ([$level_id - 1, $level_id + 1] as $adjacent_level_id) {
      $lower_level_id = min($level_id, $adjacent_level_id);
      if ($lower_level_id >= 0) {
        continue;
      }
      $canonical = $this->copies->publishedDistrictSurfaceCanon(
        (string) $request['world_id'],
        $adjacent_level_id,
        [(string) $request['district_h3']],
      );
      if (empty($canonical['hexes'])) {
        continue;
      }
      $adjacent_ceiling_height = $canonical['districts'][(string) $request['district_h3']]['ceiling_height_ft'] ?? NULL;
      if (!is_int($adjacent_ceiling_height) || $adjacent_ceiling_height < 1) {
        throw new \RuntimeException('forest_cave_vertical_canon_ceiling_height_invalid');
      }
      $report['checked_levels'][] = $adjacent_level_id;
      foreach ($candidate_hexes as $h3 => $candidate_hex) {
        $adjacent_hex = $canonical['hexes'][$h3] ?? NULL;
        if (!is_array($adjacent_hex)) {
          continue;
        }
        if (isset($transition_hexes[$h3])) {
          $report['transition_exemptions']++;
          continue;
        }
        $report['overlap_count']++;
        $candidate_elevation = (int) $candidate_hex['elevation_ft'];
        if (!is_int($adjacent_hex['elevation_ft'] ?? NULL)) {
          throw new \RuntimeException('forest_cave_vertical_canon_elevation_invalid:' . $h3);
        }
        $adjacent_elevation = (int) $adjacent_hex['elevation_ft'];
        if ($level_id < $adjacent_level_id) {
          $candidate_max = min(
            $report['changes'][$h3]['to_ft'] ?? $candidate_elevation,
            $adjacent_elevation + $candidate_ceiling_height - 5,
          );
          $candidate_elevation = $candidate_max;
        }
        else {
          $candidate_min = max(
            $report['changes'][$h3]['to_ft'] ?? $candidate_elevation,
            $adjacent_elevation - $adjacent_ceiling_height + 5,
          );
          $candidate_elevation = $candidate_min;
        }
        if ($candidate_elevation < -20 || $candidate_elevation > 20) {
          throw new \RuntimeException(sprintf(
            'forest_cave_vertical_elevation_separation_impossible:%s:%d:%d',
            $h3,
            $level_id,
            $adjacent_level_id,
          ));
        }
        $original_elevation = (int) $candidate_hex['elevation_ft'];
        if ($candidate_elevation !== $original_elevation) {
          $lock_key = (int) ($candidate_hex['q'] ?? 0) . ':' . (int) ($candidate_hex['r'] ?? 0);
          if (isset($this->lockedElevationCells($aggregate)[$lock_key])) {
            throw new \RuntimeException(sprintf(
              'forest_cave_vertical_elevation_locked_conflict:%s:%d:%d',
              $h3,
              $original_elevation,
              $candidate_elevation,
            ));
          }
          $report['changes'][$h3] = [
            'q' => (int) ($candidate_hex['q'] ?? 0),
            'r' => (int) ($candidate_hex['r'] ?? 0),
            'from_ft' => $original_elevation,
            'to_ft' => $candidate_elevation,
          ];
        }
      }
    }
    $report['checked_levels'] = array_values($report['checked_levels']);
    return $report;
  }

  /**
   * Read committed adjacent canon for the requested campaign/world/level.
   */
  private function adjacentCanonSurface(array $request): array {
    $ring = H3SpatialHelper::h3GridDisk((string) $request['district_h3'], 1);
    return $this->copies->campaignDistrictSurfaceCanon(
      (int) $request['campaign_id'],
      (string) $request['world_id'],
      (int) $request['level_id'],
      array_values(array_slice($ring, 1)),
    );
  }

  /**
   * @return array<string,true>
   */
  private function lockedElevationCells(array $aggregate): array {
    $result = [];
    $overrides = $aggregate['metadata']['district_hex_overrides'] ?? NULL;
    if (!is_array($overrides)) {
      return $result;
    }
    foreach ($overrides as $placement_overrides) {
      if (!is_array($placement_overrides)) {
        continue;
      }
      foreach ($placement_overrides as $key => $override) {
        if (is_array($override) && array_key_exists('elevation_ft', $override)) {
          $result[(string) $key] = TRUE;
        }
      }
    }
    return $result;
  }

  private function generate(array $request, string $source_id): array {
    $center = H3SpatialHelper::h3CellCenter($request['district_h3']);
    $entry = H3SpatialHelper::latLngToH3Index($center['latitude'], $center['longitude'], 14);
    if (H3SpatialHelper::h3CellParent($entry, 10) !== $request['district_h3']) {
      throw new \RuntimeException('forest_cave_district_center_invalid');
    }
    $footprint = H3SpatialHelper::districtTacticalCells($entry);
    $footprint_set = array_fill_keys($footprint, TRUE);
    $border = [];
    $neighbors = array_fill_keys(array_slice(H3SpatialHelper::h3GridDisk($request['district_h3'], 1), 1), TRUE);
    foreach ($footprint as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (!isset($footprint_set[$neighbor])) {
          $other = H3SpatialHelper::h3CellParent($neighbor, 10);
          if (!isset($neighbors[$other])) {
            continue;
          }
          $pair = [$cell, $neighbor];
          sort($pair, SORT_STRING);
          $key = implode(':', $pair);
          if (!isset($border[$other]) || $key < $border[$other]['key']) {
            $border[$other] = ['key' => $key, 'cell' => $cell];
          }
        }
      }
    }
    if (count($border) !== count($neighbors)) {
      throw new \RuntimeException('forest_cave_native_border_unavailable');
    }
    $seed = hash('sha256', json_encode([$request['seed'], $source_id], JSON_THROW_ON_ERROR));
    $transition_cells = array_values(array_unique(array_column($border, 'cell')));
    $stairs = [];
    $vertical_transitions = [];
    $pairs = ['down' => $request['level_id']];
    if ($request['level_id'] < PHP_INT_MAX) {
      $pairs['up'] = $request['level_id'] + 1;
    }
    foreach ($pairs as $direction => $upper_level) {
      $paired_below = ($request['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER)
        === ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW
        && $upper_level === 0;
      $opening_profile = DistrictProfileRegistry::profileForLevel($upper_level);
      if (
        !$paired_below
        && !ForestCaveDistrictPlanner::proposesDownward(
          (string) $request['campaign_id'],
          $request['world_id'],
          $request['district_h3'],
          $upper_level,
          $opening_profile,
        )
      ) {
        continue;
      }
      $sign = abs($upper_level % 2) === 0 ? 1 : -1;
      $path_length = ForestCaveDistrictPlanner::transitionPathLength(
        (string) $request['campaign_id'],
        $request['world_id'],
        $request['district_h3'],
        $upper_level,
        $opening_profile,
      );
      $path = [];
      for ($i = 1; $i <= $path_length; $i++) {
        $cell = H3SpatialHelper::h3CellAtOffset($entry, $sign * $i, 0);
        if (!isset($footprint_set[$cell])) {
          throw new \RuntimeException('forest_cave_vertical_path_outside_district');
        }
        $path[] = $cell;
      }
      $stairs[$direction] = $path;
      $upper = $direction === 'down';
      $elevation_profile = DistrictTransitionRules::elevationProfileForLength($upper, $path_length);
      $vertical_transitions[] = [
        'transition_id' => 'generated-' . substr(hash('sha256', json_encode([
          $request['campaign_id'],
          $request['world_id'],
          $request['district_h3'],
          $upper_level,
          $opening_profile,
        ], JSON_THROW_ON_ERROR)), 0, 32),
        'kind' => 'elevation_transition',
        'direction' => $direction,
        'upper' => $upper,
        'from_level_id' => $request['level_id'],
        'to_level_id' => $direction === 'down' ? $request['level_id'] - 1 : $request['level_id'] + 1,
        'profile_id' => $opening_profile,
        'path_h3' => $path,
        'path_length' => $path_length,
        'transfer_h3' => $path[$path_length - 1],
        'elevations_ft' => $elevation_profile,
        'allowed_movement_modes' => ['land', 'climb'],
      ];
      $transition_cells = array_values(array_unique([...$transition_cells, ...$path]));
    }
    $proposal = ForestCaveDistrictPlanner::plan($footprint, $entry, $transition_cells, $seed, $request['level_id']);
    $proposal['stairs'] = $stairs;
    $proposal['vertical_transitions'] = $vertical_transitions;
    $elevations = [];
    $elevation_overrides = [];
    foreach ($vertical_transitions as $transition) {
      foreach ($transition['path_h3'] as $index => $cell) {
        $elevation = (int) $transition['elevations_ft'][$index];
        $elevations[$cell] = $elevation;
        $offset = H3SpatialHelper::h3CellOffset($entry, $cell);
        $elevation_overrides[$offset['q'] . ':' . $offset['r']] = [
          'elevation_ft' => $elevation,
          'vertical_transition_id' => $transition['transition_id'],
          'vertical_transition_index' => $index,
          'vertical_transition_role' => $index === count($transition['path_h3']) - 1 ? 'transfer' : 'path',
        ];
      }
    }
    $obstacles = array_column($proposal['obstacles'], NULL, 'h3_index');
    $opening_cells = [$entry];
    foreach ($vertical_transitions as $transition) {
      $transfer = (string) ($transition['transfer_h3'] ?? '');
      if ($transfer !== '') {
        $opening_cells[] = $transfer;
      }
    }
    $dim_lighting_cells = self::openingLightingCells($opening_cells);
    $hexes = [];
    foreach ($proposal['cells'] as $cell) {
      $hex = H3SpatialHelper::h3CellOffset($entry, $cell['h3_index']) + [
        'terrain_type' => $cell['terrain_type'],
        'passable' => $cell['passable'],
        'elevation_ft' => $elevations[$cell['h3_index']] ?? 0,
        'lighting' => self::lightingForGeneratedCell(
          (int) $request['level_id'],
          (string) $cell['h3_index'],
          $dim_lighting_cells,
        ),
      ];
      if (isset($obstacles[$cell['h3_index']])) {
        $obstacle = $obstacles[$cell['h3_index']];
        $hex['objects'] = [[
          'object_id' => $obstacle['type'],
          'category' => 'obstacle',
          'label' => str_replace('_', ' ', $obstacle['type']),
          'description' => $obstacle['description'],
          'passable' => FALSE,
          'blocks_movement' => TRUE,
        ]];
        $hex['passable'] = FALSE;
      }
      $hexes[] = $hex;
    }
    $version_id = DistrictSurfaceCompiler::stableUuid($source_id . ':v1');
    $placement = [
      'placement_id' => 'ground',
      'room_id' => $source_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'is_level_entrance' => TRUE,
    ];
    $name = $request['level_id'] === 0 ? 'Forest district' : 'Cave district';
    $aggregate = [
      'schema_version' => '1.0.0',
      'kind' => 'district',
      'dungeon_id' => $source_id,
      'name' => $name,
      'description' => $proposal['description'],
      'room_placements' => [$placement],
      'metadata' => [
        'world_id' => $request['world_id'],
        'level_id' => $request['level_id'],
        'ceiling_height_ft' => $request['level_id'] === 0 ? 1000 : 15,
        'map_context_id' => 'generated-' . $request['campaign_id'],
        'generated_campaign_id' => $request['campaign_id'],
        'h3_origin' => H3SpatialHelper::h3CellCenter($entry),
        'district_start_location' => [
          'world_id' => $request['world_id'],
          'level_id' => $request['level_id'],
          'district_id' => $request['district_h3'],
          'tactical_hex_id' => $entry,
        ],
        'theme' => $proposal['profile'],
        'district_hex_overrides' => ['' => $elevation_overrides],
        'vertical_transitions' => $vertical_transitions,
      ],
    ];
    if ($this->elevations instanceof DistrictElevationService) {
      $this->elevations->fillDistrictElevation($aggregate);
    }
    $ground = [
      'room_id' => $source_id,
      'name' => $name,
      'description' => $proposal['description'],
      'room_type' => 'street',
      'hexes' => $hexes,
      'entry_ports' => [['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      'metadata' => ['tags' => [$proposal['profile']], 'runtime_generated' => TRUE],
    ];
    $aggregate['metadata']['compiled_surface'] = DistrictSurfaceCompiler::compile($aggregate, ['ground' => $ground], $source_id);
    return [
      'request' => $request,
      'proposal' => $proposal,
      'ground' => $ground,
      'canonical' => [
        'source' => ['dungeon_id' => $source_id, 'version_id' => $version_id],
        'version_row' => ['version_id' => $version_id, 'version' => '1.0.0'],
        'aggregate' => $aggregate,
        'entrance_placement' => $placement,
      ],
    ];
  }

  /**
   * @param list<string> $opening_cells
   *
   * @return array<string, true>
   */
  public static function openingLightingCells(array $opening_cells): array {
    $dim = [];
    foreach ($opening_cells as $opening) {
      $opening = strtolower(trim((string) $opening));
      if ($opening === '') {
        continue;
      }
      foreach (H3SpatialHelper::h3GridDisk($opening, 1) as $h3) {
        $dim[strtolower($h3)] = TRUE;
      }
    }
    return $dim;
  }

  /**
   * @param array<string, true> $dim_lighting_cells
   */
  public static function lightingForGeneratedCell(int $level_id, string $h3, array $dim_lighting_cells): string {
    if ($level_id === 0) {
      return 'bright_light';
    }
    return isset($dim_lighting_cells[strtolower(trim($h3))]) ? 'dim_light' : 'darkness';
  }

}
