<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobExecutorDispatcher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictQueueSubmission;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\AuthoredDistrictCopyQueueWorker;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * FLOW 1: discovers and materializes canonical published districts for H3 scope.
 *
 * Discovery is anchored on canonical published dungeons identified by world,
 * level, and R10 district only. Materialization is driven through the district
 * job ledger and executor dispatcher (authored_copy jobs). Global H3 room cells
 * and explicit connections are never used to discover districts.
 */
class NativeH3DistrictLoader {

  private const ENDPOINT_PENDING = '__pending__';

  public const STATE_QUEUED = 'queued';
  public const STATE_COPYING = 'copying';
  public const STATE_INDEXED = 'indexed';
  public const STATE_CONNECTORIZING = 'connectorizing';
  public const STATE_READY = 'ready';
  public const STATE_BLOCKED = 'blocked';
  public const STATE_FAILED = 'failed';

  public const CONTRACT_READY = 'ready';
  public const CONTRACT_LOADING = 'loading';
  public const CONTRACT_MISSING = 'missing';
  public const CONTRACT_BLOCKED = 'blocked';
  public const CONTRACT_FAILED = 'failed';

  private const VALID_STATES = [
    self::STATE_QUEUED,
    self::STATE_COPYING,
    self::STATE_INDEXED,
    self::STATE_CONNECTORIZING,
    self::STATE_READY,
    self::STATE_BLOCKED,
    self::STATE_FAILED,
  ];

  private const BLOCKED_RETRY_AFTER = 5;
  private const VERTICAL_PORT_KINDS = ['stairs', 'one_way_drop'];
  private const JOB_PROFILE_ID = 'native_h3';

  private readonly ConnectorDefinitionService $connectors;

  public function __construct(
    private readonly Connection $database,
    private readonly PublishedDistrictCopyService $copy,
    ?ConnectorDefinitionService $connectors = NULL,
    private readonly ?TimeInterface $time = NULL,
    private readonly ?DistrictJobLedger $jobs = NULL,
    private readonly ?DistrictJobExecutorDispatcher $dispatcher = NULL,
    private readonly ?QueueFactory $queues = NULL,
    private readonly ?DistrictQueueSubmission $queueSubmission = NULL,
  ) {
    $this->connectors = $connectors ?? new ConnectorDefinitionService($this->database);
  }

  /**
   * Validates and orders the requested R10 district keys.
   *
   * @param array<int,string> $chunks
   *   Requested R10 district ids or R11 chunk ids.
   *
   * @return array<int,string>
   *   Sorted unique R10 district ids.
   */
  public function requestedDistricts(array $chunks): array {
    $r10s = [];
    foreach ($chunks as $chunk) {
      $value = $this->normalizeDistrictId($chunk);
      $r10s[$value] = TRUE;
    }
    $keys = array_keys($r10s);
    sort($keys, SORT_STRING);
    return $keys;
  }

  /**
   * Resolves discovery and materialization state for each requested district.
   *
   * Each entry exposes: state (ready|loading|missing|blocked|failed),
   * district_id (canonical R10), version, job_key, retryAfter, message.
   *
   * @param array<int,string> $chunks
   *   Requested R10 district ids or R11 chunk ids.
   *
   * @return array<string,array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}>
   *   Contract entries keyed by the requested chunk string.
   */
  public function load(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    array $chunks,
  ): array {
    return $this->loadForIdentity($campaign_id, $world_id, $level_id, $context, $chunks, FALSE);
  }

  /**
   * Resolves one target district by its current canonical dungeon identity.
   *
   * @return array<string,mixed>
   *   Readiness entry for the requested R10 district.
   */
  public function loadCanonicalDistrict(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $district_id,
  ): array {
    $district_id = $this->normalizeDistrictId($district_id);
    $ready = $this->loadReadyCanonicalTarget($campaign_id, $world_id, $level_id, $district_id);
    if ($ready !== NULL) {
      return $ready;
    }
    return $this->loadForIdentity($campaign_id, $world_id, $level_id, '', [$district_id], TRUE)[$district_id];
  }

  /**
   * Return an already-materialized current canonical target without loading it.
   */
  private function loadReadyCanonicalTarget(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $district_id,
    string $job_context = 'canonical-target',
  ): ?array {
    [$campaign_id, $world_id, $level_id] = $this->assertIdentity(
      $campaign_id,
      $world_id,
      $level_id,
      '',
      TRUE,
    );
    $canonical = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id', 'publication_status'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('district_h3', $district_id)
      ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($canonical) !== 1
      || ($canonical[0]['publication_status'] ?? NULL) !== 'published'
      || trim((string) ($canonical[0]['published_version_id'] ?? '')) === '') {
      return NULL;
    }

    $source_dungeon_id = (string) $canonical[0]['dungeon_id'];
    $source_version_id = (string) $canonical[0]['published_version_id'];
    $runtime_id = $this->copy->runtimeDistrictIdForTuple(
      $campaign_id,
      $world_id,
      $level_id,
      $district_id,
    );
    $runtime = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'source_version_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($runtime) === 0) {
      return NULL;
    }
    if (count($runtime) !== 1
      || (string) $runtime[0]['source_dungeon_id'] !== $source_dungeon_id) {
      throw new \RuntimeException('canonical_district_runtime_identity_conflict:' . $district_id);
    }
    if ((string) $runtime[0]['source_version_id'] !== $source_version_id) {
      $refreshed = $this->copy->refreshCampaignCopy($campaign_id, [
        'dungeon_id' => $source_dungeon_id,
        'version_id' => $source_version_id,
      ]);
      if ((string) ($refreshed['source_version_id'] ?? '') !== $source_version_id) {
        throw new \RuntimeException('canonical_district_refresh_version_invalid:' . $source_version_id);
      }
    }

    $entry = $this->contractEntry(
      self::CONTRACT_READY,
      $district_id,
      $source_version_id,
      $this->jobKey($campaign_id, $world_id, $level_id, $job_context, $district_id),
      'District ready.',
    );
    $entry['source_id'] = $source_dungeon_id;
    $entry['source_version_id'] = $source_version_id;
    $entry['runtime_dungeon_id'] = (string) $runtime[0]['dungeon_id'];
    return $entry;
  }

  /**
   * Looks up one current canonical district by its world/level/R10 tuple.
   *
   * @return array<string,mixed>|NULL
   *   Canonical identity plus validated published package, or NULL when no
   *   current published district owns the tuple.
   *
   * @throws \RuntimeException
   *   When the tuple is conflicted or its canonical migration is blocked.
   */
  public function canonicalDistrictByTuple(
    string $world_id,
    int $level_id,
    string $district_h3,
    int $h3_resolution = H3SpatialHelper::DISTRICT_RESOLUTION,
  ): ?array {
    $world_id = trim($world_id);
    if ($world_id === '') {
      throw new \InvalidArgumentException('native_h3_district_loader_world_invalid');
    }
    if ($h3_resolution !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('native_h3_district_loader_resolution_invalid');
    }
    $district = strtolower(trim($district_h3));
    if (!preg_match('/^[0-9a-f]{15}$/D', $district)
      || H3SpatialHelper::h3CellResolution($district) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('native_h3_district_loader_requested_chunk_invalid');
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_dungeons')) {
      return NULL;
    }
    $result = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution', 'publication_status'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('district_h3', $district)
      ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
      ->orderBy('dungeon_id')
      ->execute();
    $rows = [];
    while (($row = $result->fetchAssoc()) !== FALSE) {
      $rows[] = $row;
    }
    if ($rows === []) {
      return NULL;
    }
    if (count($rows) > 1) {
      $owners = array_map(static fn(array $row): string => (string) $row['dungeon_id'], $rows);
      throw new \RuntimeException(sprintf(
        'Canonical district identity is conflicted for district %s (owners %s and %s).',
        $district,
        $owners[0],
        $owners[1],
      ));
    }
    $row = $rows[0];
    if (($row['publication_status'] ?? '') === 'migration_blocked') {
      throw new \RuntimeException(sprintf('Canonical district identity migration is blocked for district %s.', $district));
    }
    if (($row['publication_status'] ?? '') !== 'published') {
      return NULL;
    }
    $version = trim((string) ($row['published_version_id'] ?? ''));
    if ($version === '') {
      return NULL;
    }
    $payload = $this->loadPublishedPackage((string) $row['dungeon_id'], $version);
    if (!is_array($payload) || ($payload['kind'] ?? 'district') !== 'district') {
      throw new \RuntimeException(sprintf('Published district copy package %s is missing or not a district.', $version));
    }
    $entry_h3 = strtolower(trim((string) ($payload['entry_h3_index_res14'] ?? '')));
    if ($entry_h3 === ''
      || H3SpatialHelper::h3CellResolution($entry_h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
      || H3SpatialHelper::h3CellParent($entry_h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
      throw new \RuntimeException(sprintf('Published district copy package %s payload identity does not match its canonical identity columns.', $version));
    }
    $context = $this->assertPackageIdentity($row + ['version_id' => $version], $payload, $district);
    return [
      'dungeon_id' => (string) $row['dungeon_id'],
      'version_id' => $version,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_h3' => $district,
      'h3_resolution' => H3SpatialHelper::DISTRICT_RESOLUTION,
      'map_context_id' => $context,
      'entry_h3_index_res14' => $entry_h3,
      'package' => $payload,
    ];
  }

  /**
   * Decides whether an adjacent-level district is an eligible ±1 neighbor.
   *
   * Eligibility requires a canonical vertical connector (stairs or
   * one-way drop) between the two districts' current published packages whose
   * R14 endpoints are H3-adjacent and committed in each district's room cells.
   * Returns `not_applicable` when no traversable vertical canonical transition
   * exists.
   *
   * @return array<string,mixed>
   *   Decision with `status` (`eligible`, `not_applicable`, or `blocked`) and
   *   `reason`.
   */
  public function verticalNeighborhoodEligibility(
    string $world_id,
    int $from_level_id,
    string $origin_r10,
    int $target_level_id,
    string $target_r10,
    string $from_source_dungeon_id = '',
    string $target_source_dungeon_id = '',
  ): array {
    $world_id = trim($world_id);
    $origin_r10 = strtolower(trim($origin_r10));
    $target_r10 = strtolower(trim($target_r10));
    if ($world_id === ''
      || !preg_match('/^[0-9a-f]{15}$/D', $origin_r10)
      || !preg_match('/^[0-9a-f]{15}$/D', $target_r10)
      || H3SpatialHelper::h3CellResolution($origin_r10) !== H3SpatialHelper::DISTRICT_RESOLUTION
      || H3SpatialHelper::h3CellResolution($target_r10) !== H3SpatialHelper::DISTRICT_RESOLUTION
      || abs($from_level_id - $target_level_id) !== 1) {
      return ['status' => 'not_applicable', 'reason' => 'invalid_vertical_tuple'];
    }
    $schema = $this->database->schema();
    if (!$schema->tableExists('dungeoncrawler_content_dungeons')
      || !$schema->tableExists('dungeoncrawler_content_connections')
      || !$schema->tableExists('dungeoncrawler_content_h3_room_cells')
      || !$schema->tableExists('dungeoncrawler_content_district_copy_packages')) {
      return ['status' => 'not_applicable', 'reason' => 'canonical_tables_missing'];
    }
    try {
      $origin = $this->canonicalDistrictByTuple($world_id, $from_level_id, $origin_r10);
      $target = $this->canonicalDistrictByTuple($world_id, $target_level_id, $target_r10);
    }
    catch (\RuntimeException $exception) {
      return ['status' => 'blocked', 'reason' => trim($exception->getMessage())];
    }
    if ($origin === NULL || $target === NULL) {
      return ['status' => 'not_applicable', 'reason' => 'canonical_district_missing'];
    }
    if ($from_source_dungeon_id !== '' && $from_source_dungeon_id !== $origin['dungeon_id']) {
      return ['status' => 'not_applicable', 'reason' => 'origin_district_mismatch'];
    }
    if ($target_source_dungeon_id !== '' && $target_source_dungeon_id !== $target['dungeon_id']) {
      return ['status' => 'not_applicable', 'reason' => 'target_district_mismatch'];
    }
    $rows = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('world_id', $world_id)
      ->isNotNull('to_dungeon_id')
      ->condition('to_dungeon_id', '', '<>')
      ->condition($this->database->condition('OR')
        ->condition('dungeon_id', [$origin['dungeon_id'], $target['dungeon_id']], 'IN')
        ->condition('to_dungeon_id', [$origin['dungeon_id'], $target['dungeon_id']], 'IN'))
      ->orderBy('connection_id')
      ->execute();
    $vertical = [];
    while (($row = $rows->fetchAssoc()) !== FALSE) {
      $from_source = trim((string) ($row['dungeon_id'] ?? ''));
      $to_source = trim((string) ($row['to_dungeon_id'] ?? ''));
      $pair = [$from_source, $to_source];
      sort($pair);
      $expected = [$origin['dungeon_id'], $target['dungeon_id']];
      sort($expected);
      if ($pair !== $expected) {
        continue;
      }
      if (!in_array((string) ($row['kind'] ?? ''), self::VERTICAL_PORT_KINDS, TRUE)) {
        continue;
      }
      if ((string) ($row['default_state'] ?? 'open') === 'destroyed') {
        continue;
      }
      $from_level = (int) ($row['from_level_id'] ?? 0);
      $to_level = (int) ($row['to_level_id'] ?? 0);
      if (abs($from_level - $to_level) !== 1
        || !in_array($origin['level_id'], [$from_level, $to_level], TRUE)
        || !in_array($target['level_id'], [$from_level, $to_level], TRUE)) {
        continue;
      }
      $from_h3 = strtolower(trim((string) ($row['from_h3_index_res14'] ?? '')));
      $to_h3 = strtolower(trim((string) ($row['to_h3_index_res14'] ?? '')));
      if ($from_h3 === '' || $to_h3 === ''
        || H3SpatialHelper::h3CellResolution($from_h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || H3SpatialHelper::h3CellResolution($to_h3) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
        continue;
      }
      $from_district = (int) $from_level === $origin['level_id'] ? $origin : $target;
      $to_district = (int) $to_level === $origin['level_id'] ? $origin : $target;
      if (H3SpatialHelper::h3CellParent($from_h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $from_district['district_h3']
        || H3SpatialHelper::h3CellParent($to_h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $to_district['district_h3']
        || $from_district['dungeon_id'] !== $from_source
        || $to_district['dungeon_id'] !== $to_source) {
        continue;
      }
      if (!in_array($to_h3, H3SpatialHelper::h3GridDisk($from_h3, 1), TRUE)) {
        continue;
      }
      if (!$this->roomCellExists($from_district['dungeon_id'], $from_h3)
        || !$this->roomCellExists($to_district['dungeon_id'], $to_h3)) {
        continue;
      }
      $direction = (string) ($row['direction'] ?? 'bidirectional');
      if (in_array($direction, ['bidirectional', 'one_way'], TRUE)) {
        $vertical[] = (string) ($row['connection_id'] ?? '');
      }
    }
    if ($vertical === []) {
      return ['status' => 'not_applicable', 'reason' => 'no_traversable_vertical_transition'];
    }
    return [
      'status' => 'eligible',
      'reason' => 'vertical_canonical_transition',
      'connection_ids' => array_values(array_unique($vertical)),
    ];
  }

  /**
   * Checks whether a canonical R14 room cell is committed for a district.
   */
  private function roomCellExists(string $dungeon_id, string $h3): bool {
    return (int) $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
      ->condition('dungeon_id', $dungeon_id)
      ->condition('h3_index', $h3)
      ->condition('h3_resolution', H3SpatialHelper::TACTICAL_RESOLUTION)
      ->condition('cell_role', 'room_hex')
      ->countQuery()
      ->execute()
      ->fetchField() > 0;
  }

  /**
   * Resolves discovery and materialization state for requested districts.
   *
   * @param array<int,string> $chunks
   *   Requested R10 districts or R11 chunks.
   * @param string $context
   *   Map context, or empty for a canonical target lookup.
   *
   * @return array<string,array<string,mixed>>
   *   Contract entries keyed by requested district or chunk.
   */
  private function loadForIdentity(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    array $chunks,
    bool $allow_empty_context,
  ): array {
    [$campaign_id, $world_id, $level_id, $context] = $this->assertIdentity(
      $campaign_id,
      $world_id,
      $level_id,
      $context,
      $allow_empty_context,
    );
    $requested = $this->requestedDistricts($chunks);
    $requested_by_chunk = [];
    foreach ($chunks as $chunk) {
      $requested_by_chunk[(string) $chunk] = $this->normalizeDistrictId($chunk);
    }

    $entries = [];
    $contract_context = $context !== '' ? $context : 'canonical-target';
    foreach ($requested_by_chunk as $chunk => $district) {
      $ready = $this->loadReadyCanonicalTarget(
        $campaign_id,
        $world_id,
        $level_id,
        $district,
        $contract_context,
      );
      if ($ready === NULL) {
        continue;
      }
      $entries[$chunk] = $ready;
      unset($requested_by_chunk[$chunk]);
    }
    if ($requested_by_chunk === []) {
      return $entries;
    }
    $requested = array_values(array_unique(array_values($requested_by_chunk)));
    $discovered = $this->discover($world_id, $level_id, $context, $requested);
    foreach ($requested_by_chunk as $chunk => $district) {
      if (!isset($discovered[$district])) {
        $entries[$chunk] = $this->contractEntry(
          self::CONTRACT_MISSING,
          $district,
          NULL,
          $this->jobKey($campaign_id, $world_id, $level_id, $contract_context, $district),
          'No published district package matches this world, level, context, and district.',
        );
        $entries[$chunk] += $this->provenanceForPackage(NULL, NULL);
        continue;
      }
      $provenance = $this->provenanceForPackage($discovered[$district]['package'] ?? NULL, $discovered[$district]);
      if (isset($discovered[$district]['blocked'])) {
        $entry = $this->emitState(
          $campaign_id,
          $world_id,
          $level_id,
          (string) ($discovered[$district]['map_context_id'] ?? $contract_context),
          $district,
          self::STATE_BLOCKED,
          NULL,
          (string) $discovered[$district]['blocked'],
        );
        $entry['source_id'] = NULL;
        $entries[$chunk] = $entry + $provenance;
        continue;
      }
      $entry = $this->materialize(
        $campaign_id,
        $world_id,
        $level_id,
        (string) ($discovered[$district]['map_context_id'] ?? $context),
        $district,
        $discovered[$district],
      );
      $entry['source_id'] = (string) ($discovered[$district]['dungeon_id'] ?? '');
      $entries[$chunk] = $entry + $provenance;
    }
    return $entries;
  }

  /**
   * Describes where a district's canonical package came from and what it holds.
   *
   * `source_mode` is `authored_storyline` only when the canonical package
   * carries storyline authoring provenance; `storyline_refs` is emitted only
   * for that mode. Generated packages built by the campaign generator or the
   * district editor report `generated`; everything else is a pre-existing
   * canonical package (`canonical_existing`).
   *
   * @param array<string,mixed>|NULL $package
   *   Published district copy package payload, or NULL when none was found.
   * @param array<string,mixed>|NULL $entry
   *   Discovered loader entry (carries canonical identity fields).
   *
   * @return array<string,mixed>
   *   Provenance keys merged into loader entries and status envelopes.
   */
  public function provenanceForPackage(?array $package, ?array $entry): array {
    $source_id = is_array($entry) ? (string) ($entry['dungeon_id'] ?? '') : '';
    $source_version_id = is_array($entry) ? (string) ($entry['version_id'] ?? '') : '';
    if ($source_id === '' && is_array($package)) {
      $source_id = (string) ($package['source_dungeon_id'] ?? $package['published']['source']['dungeon_id'] ?? '');
    }
    if ($source_version_id === '' && is_array($package)) {
      $source_version_id = (string) ($package['source_version_id'] ?? $package['published']['version_row']['version_id'] ?? '');
    }
    $canonical_metadata = is_array($package['published']['aggregate']['metadata'] ?? NULL)
      ? $package['published']['aggregate']['metadata']
      : (is_array($package['map_data']['hex_map']['metadata']['canonical_metadata'] ?? NULL)
        ? $package['map_data']['hex_map']['metadata']['canonical_metadata']
        : []);
    $runtime_metadata = is_array($package['map_data']['district']['metadata'] ?? NULL)
      ? $package['map_data']['district']['metadata']
      : [];
    $name = trim((string) ($package['name'] ?? $package['map_data']['name'] ?? $package['published']['aggregate']['name'] ?? ''));

    $storyline_draft_id = trim((string) ($canonical_metadata['storyline_item_draft_id'] ?? ''));
    $storyline_locations = is_array($canonical_metadata['storyline_item_locations'] ?? NULL)
      ? $canonical_metadata['storyline_item_locations']
      : [];
    $storyline_hex_items = 0;
    foreach ((array) ($package['published']['aggregate']['metadata']['compiled_surface']['hexes'] ?? []) as $hex) {
      if (is_array($hex) && is_array($hex['storyline_item_ids'] ?? NULL) && $hex['storyline_item_ids'] !== []) {
        $storyline_hex_items++;
      }
    }
    $storyline_refs = [];
    if ($storyline_draft_id !== '') {
      $storyline_refs[] = $storyline_draft_id;
    }
    foreach (array_keys($storyline_locations) as $h3) {
      $storyline_refs[] = (string) $h3;
    }
    $storyline_refs = array_values(array_unique(array_filter($storyline_refs, static fn(string $ref): bool => $ref !== '')));
    $authored_storyline = $storyline_refs !== [] || $storyline_hex_items > 0;

    $generated_campaign_id = is_int($canonical_metadata['generated_campaign_id'] ?? NULL)
      ? (int) $canonical_metadata['generated_campaign_id']
      : 0;
    $campaign_generated_scope = ($runtime_metadata['campaign_source']['canonical_scope'] ?? '') === 'campaign_generated';
    $editor_provenance = ($canonical_metadata['provenance']['source'] ?? '') === 'dungeon_editor';
    $generated = $generated_campaign_id > 0 || $campaign_generated_scope || $editor_provenance;
    $generation_path = NULL;
    $reason = '';
    if ($authored_storyline) {
      $source_mode = 'authored_storyline';
      $source_kind = 'authored_storyline';
      $design_mode = (string) ($canonical_metadata['authoring_mode'] ?? $canonical_metadata['generation_mode'] ?? '');
      if ($design_mode !== '') {
        $generation_path = $design_mode;
      }
      $reason = 'Canonical package carries storyline authoring provenance.';
    }
    elseif ($generated) {
      $source_mode = 'generated';
      $source_kind = 'generated';
      $generation_path = $editor_provenance ? 'district_editor' : 'forest_cave_generator';
      $reason = $editor_provenance
        ? 'Canonical package was generated by the district editor.'
        : 'Canonical package was generated by the campaign district generator.';
    }
    elseif ($package !== NULL) {
      $source_mode = 'canonical_existing';
      $source_kind = 'canonical_existing';
      $reason = 'Canonical package already existed before this campaign requested it.';
    }
    else {
      $source_mode = 'canonical_existing';
      $source_kind = 'canonical_existing';
      $reason = 'No canonical district package matches this target.';
    }

    $realized_rooms = 0;
    $room_row = $package['room_row'] ?? NULL;
    if (is_array($room_row) && trim((string) ($room_row['room_id'] ?? '')) !== '') {
      $realized_rooms = 1;
    }
    elseif (is_array($package['published']['aggregate']['room_placements'] ?? NULL)) {
      $realized_rooms = count(array_filter((array) $package['published']['aggregate']['room_placements'], 'is_array'));
    }
    $hexes = $package['published']['aggregate']['metadata']['compiled_surface']['hexes']
      ?? $package['map_data']['district']['hexes']
      ?? NULL;
    $realized_cells = is_array($hexes) ? count($hexes) : 0;

    $district_name = $name !== '';
    if (!$district_name && is_array($package)) {
      // Contract error rather than silent fallback inference.
      $source_id = $source_id !== '' ? $source_id : 'unknown';
      throw new \UnexpectedValueException(sprintf(
        'native_h3_district_provenance_contract_error:district_name_missing:%s',
        $source_id,
      ));
    }
    $result = [
      'name' => $district_name ? $name : NULL,
      'district_name' => $district_name ? $name : NULL,
      'source_mode' => $source_mode,
      'canonical_source_kind' => $source_kind,
      'generation_path' => $generation_path,
      'canonical_source_reason' => $reason,
      'realized_rooms' => $realized_rooms,
      'realized_cells' => $realized_cells,
      'realized_room_count' => $realized_rooms,
      'realized_cell_count' => $realized_cells,
      'storyline_attachment_ids' => $authored_storyline ? $storyline_refs : [],
      'storyline_attachment_labels' => [],
      'storyline_refs' => $authored_storyline ? $storyline_refs : [],
    ];
    if ($source_id !== '') {
      $result['source_id'] = $source_id;
    }
    if ($source_version_id !== '') {
      $result['source_version_id'] = $source_version_id;
    }
    return $result;
  }

  /**
   * Emits a job readiness state for one district job.
   *
   * The ledger row is owned by the district job ledger; this maps an internal
   * readiness state onto its contract-shaped entry without persisting.
   *
   * @return array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}
   *   Contract-shaped readiness record after mapping to the external state.
   */
  public function emitState(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    string $district_id,
    string $state,
    ?string $version,
    string $message,
  ): array {
    [$campaign_id, $world_id, $level_id, $context] = $this->assertIdentity($campaign_id, $world_id, $level_id, $context);
    $district_id = strtolower(trim($district_id));
    if (!preg_match('/^[0-9a-f]{15}$/D', $district_id)
      || H3SpatialHelper::h3CellResolution($district_id) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('native_h3_district_loader_district_id_invalid');
    }
    if (!in_array($state, self::VALID_STATES, TRUE)) {
      throw new \InvalidArgumentException('native_h3_district_loader_state_invalid');
    }
    $job_key = $this->jobKey($campaign_id, $world_id, $level_id, $context, $district_id);
    return $this->contractEntry($this->contractState($state), $district_id, $version, $job_key, $message);
  }

  /**
   * Returns the persisted job record for one district, if any.
   *
   * @return array<string,mixed>|NULL
   *   The district job ledger row keyed by canonical identity, or NULL.
   */
  public function loadJobState(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    string $district_id,
  ): ?array {
    [$campaign_id, $world_id, $level_id] = $this->assertIdentity($campaign_id, $world_id, $level_id, $context);
    $district_id = $this->normalizeDistrictId($district_id);
    if ($this->jobs === NULL) {
      return NULL;
    }
    return $this->jobs->status($campaign_id, $world_id, $level_id, $district_id);
  }

  /**
   * Stable job key for a campaign/world/level/district tuple.
   *
   * @return string
   *   SHA-256 hash of the canonical district job identity.
   */
  public function jobKey(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    string $district_id,
  ): string {
    [, $world_id, , ] = $this->assertIdentity($campaign_id, $world_id, $level_id, $context);
    $district_id = $this->normalizeDistrictId($district_id);
    return hash('sha256', json_encode([
      $campaign_id,
      $world_id,
      $level_id,
      $district_id,
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Maps an internal readiness state to the external contract state.
   */
  public function contractState(string $state): string {
    return match ($state) {
      self::STATE_READY => self::CONTRACT_READY,
      self::STATE_BLOCKED => self::CONTRACT_BLOCKED,
      self::STATE_FAILED => self::CONTRACT_FAILED,
      self::STATE_QUEUED, self::STATE_COPYING, self::STATE_INDEXED, self::STATE_CONNECTORIZING => self::CONTRACT_LOADING,
      default => throw new \InvalidArgumentException('native_h3_district_loader_state_invalid'),
    };
  }

  /**
   * Discovers published canonical districts by world, level, and R10 only.
   *
   * Each R10 district must map to exactly one globally unique current
   * published canonical dungeon; the package context is not part of lookup.
   *
   * @param array<int,string> $requested
   *   Requested R10 district ids.
   *
   * @return array<string,array<string,mixed>>
   *   Discovered district entries keyed by R10 district id.
   */
  private function discover(string $world_id, int $level_id, string $context, array $requested): array {
    if ($requested === []) {
      return [];
    }
    $requested_map = array_fill_keys($requested, TRUE);
    $result = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution', 'publication_status'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('district_h3', $requested, 'IN')
      ->condition($this->database->condition('OR')
        ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
        ->isNull('h3_resolution'))
      ->orderBy('dungeon_id')
      ->execute();
    $rows = [];
    while (($row = $result->fetchAssoc()) !== FALSE) {
      $district = strtolower(trim((string) ($row['district_h3'] ?? '')));
      if (!isset($requested_map[$district])) {
        continue;
      }
      $resolution = $row['h3_resolution'] ?? NULL;
      if ($resolution !== NULL && (int) $resolution !== H3SpatialHelper::DISTRICT_RESOLUTION) {
        continue;
      }
      $version = trim((string) ($row['published_version_id'] ?? ''));
      $rows[$district][] = $row + ['version_id' => $version];
    }

    $discovered = [];
    foreach ($rows as $district => $candidates) {
      if (count($candidates) > 1) {
        $discovered[$district] = [
          'blocked' => sprintf(
            'Canonical district identity is conflicted for district %s (owners %s and %s).',
            $district,
            (string) $candidates[0]['dungeon_id'],
            (string) $candidates[1]['dungeon_id'],
          ),
          'district_id' => $district,
          'version_id' => NULL,
          'dungeon_id' => NULL,
        ];
        continue;
      }
      $row = $candidates[0];
      if (($row['publication_status'] ?? '') === 'migration_blocked') {
        $discovered[$district] = [
          'blocked' => sprintf('Canonical district identity migration is blocked for district %s.', $district),
          'district_id' => $district,
          'version_id' => NULL,
          'dungeon_id' => NULL,
        ];
        continue;
      }
      if (($row['publication_status'] ?? '') !== 'published' || (string) $row['version_id'] === '') {
        continue;
      }
      $dungeon_id = (string) $row['dungeon_id'];
      $version = (string) $row['version_id'];
      $payload = $this->loadPublishedPackage($dungeon_id, $version);
      if (!is_array($payload)) {
        throw new \RuntimeException(sprintf('Published district copy package %s has an invalid payload.', $version));
      }
      if (($payload['kind'] ?? 'district') !== 'district') {
        continue;
      }
      $entry_h3 = strtolower(trim((string) ($payload['entry_h3_index_res14'] ?? '')));
      if ($entry_h3 === '' || H3SpatialHelper::h3CellResolution($entry_h3) !== 14) {
        throw new \RuntimeException(sprintf('Published district copy package %s has an invalid entry H3 index.', $version));
      }
      $payload_district = H3SpatialHelper::h3CellParent($entry_h3, H3SpatialHelper::DISTRICT_RESOLUTION);
      if ($payload_district !== $district) {
        throw new \RuntimeException(sprintf('Published district copy package %s payload identity does not match its canonical identity columns.', $version));
      }
      $context_value = $this->assertPackageIdentity($row, $payload, $district);
      if ($context !== '' && $context_value !== $context) {
        continue;
      }
      $discovered[$district] = [
        'dungeon_id' => $dungeon_id,
        'version_id' => $version,
        'world_id' => $world_id,
        'level_id' => $level_id,
        'map_context_id' => $context_value,
        'district_id' => $district,
        'entry_h3_index_res14' => $entry_h3,
        'package' => $payload,
      ];
    }
    return $discovered;
  }

  /**
   * Hard-fails when canonical dungeon identity disagrees with the package payload.
   *
   * @param array<string,mixed> $row
   *   Canonical dungeon identity row.
   * @param array<string,mixed> $payload
   *   Decoded package payload.
   *
   * @return string
   *   The validated package map context.
   */
  private function assertPackageIdentity(array $row, array $payload, string $district): string {
    $version = (string) $row['version_id'];
    $world_id = $row['world_id'] ?? NULL;
    $level_id = $row['level_id'] ?? NULL;
    if (!is_string($world_id) || trim($world_id) === '' || !is_numeric($level_id)) {
      throw new \RuntimeException(sprintf('Published district copy package %s has an invalid world or level identity.', $version));
    }
    $context = $payload['map_context_id'] ?? NULL;
    if (!is_string($context) || trim($context) === '') {
      throw new \RuntimeException(sprintf('Published district copy package %s has an invalid map context identity.', $version));
    }
    if (($payload['world_id'] ?? NULL) !== $world_id
      || ($payload['level_id'] ?? NULL) !== (int) $level_id
      || ($payload['map_context_id'] ?? NULL) !== $context) {
      throw new \RuntimeException(sprintf('Published district copy package %s payload identity does not match its canonical identity columns.', $version));
    }
    if (trim((string) ($payload['source_dungeon_id'] ?? '')) === ''
      || trim((string) ($payload['source_dungeon_id'] ?? '')) !== (string) $row['dungeon_id']
      || trim((string) ($payload['source_version_id'] ?? '')) !== $version) {
      throw new \RuntimeException(sprintf('Published district copy package %s payload source identity is invalid.', $version));
    }
    $entry = strtolower(trim((string) ($payload['entry_h3_index_res14'] ?? '')));
    if ($entry === '' || H3SpatialHelper::h3CellResolution($entry) !== H3SpatialHelper::TACTICAL_RESOLUTION
      || H3SpatialHelper::h3CellParent($entry, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
      throw new \RuntimeException(sprintf('Published district copy package %s entry H3 cell does not belong to district %s.', $version, $district));
    }
    $start = $payload['start_location'] ?? NULL;
    if ($start !== NULL && !is_array($start)) {
      throw new \RuntimeException(sprintf('Published district copy package %s has an invalid start location identity.', $version));
    }
    if (is_array($start)
      && strtolower(trim((string) ($start['district_id'] ?? ''))) !== $district) {
      throw new \RuntimeException(sprintf('Published district copy package %s start location does not belong to district %s.', $version, $district));
    }
    $tactical = is_array($start) ? ($start['tactical_hex_id'] ?? NULL) : NULL;
    if ($tactical !== NULL && $tactical !== '') {
      $tactical = strtolower(trim((string) $tactical));
      if (H3SpatialHelper::h3CellResolution($tactical) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || H3SpatialHelper::h3CellParent($tactical, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
        throw new \RuntimeException(sprintf('Published district copy package %s start tactical cell does not belong to district %s.', $version, $district));
      }
    }
    $room_row = $payload['room_row'] ?? NULL;
    $hexes = is_array($room_row) ? ($room_row['layout_data']['hexes'] ?? NULL) : NULL;
    if (!is_array($hexes) || $hexes === []) {
      throw new \RuntimeException(sprintf('Published district copy package %s has no surface hexes for district %s.', $version, $district));
    }
    foreach ($hexes as $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException(sprintf('Published district copy package %s contains a hex outside district %s.', $version, $district));
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || H3SpatialHelper::h3CellResolution($h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
        throw new \RuntimeException(sprintf('Published district copy package %s contains a hex outside district %s.', $version, $district));
      }
    }
    foreach ($this->packageH3Cells($payload) as $field => $h3) {
      if (H3SpatialHelper::h3CellResolution($h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
        throw new \RuntimeException(sprintf('Published district copy package %s %s H3 cell %s does not belong to district %s.', $version, $field, $h3, $district));
      }
    }
    return $context;
  }

  /**
   * Collects R14 H3 identity cells declared elsewhere in a district package.
   *
   * @return array<string,string>
   *   R14 cells keyed by a descriptive field path.
   */
  private function packageH3Cells(array $payload): array {
    $cells = [];
    $room_row = is_array($payload['room_row'] ?? NULL) ? $payload['room_row'] : [];
    $layout = is_array($room_row['layout_data'] ?? NULL) ? $room_row['layout_data'] : [];
    $groups = $layout['groups'] ?? $layout['surfaces'] ?? $layout['surface_groups'] ?? NULL;
    if (is_array($layout['map_data'] ?? NULL)) {
      $map_groups = $layout['map_data']['groups'] ?? $layout['map_data']['surface_groups'] ?? NULL;
      if (is_array($map_groups)) {
        $groups = is_array($groups) ? $groups + $map_groups : $map_groups;
      }
    }
    if (is_array($groups)) {
      foreach ($groups as $key => $group) {
        if (!is_array($group)) {
          continue;
        }
        foreach (['h3_index_res14', 'h3_index', 'anchor_h3_index_res14'] as $field) {
          $value = strtolower(trim((string) ($group[$field] ?? '')));
          if ($value !== '') {
            $cells["layout:$key.$field"] = $value;
          }
        }
        foreach (($group['cells'] ?? $group['hexes'] ?? []) as $cell_key => $cell) {
          $value = is_array($cell) ? strtolower(trim((string) ($cell['h3_index_res14'] ?? $cell['h3_index'] ?? ''))) : '';
          if ($value !== '') {
            $cells["layout:$key.cells.$cell_key"] = $value;
          }
        }
      }
    }
    $published = is_array($payload['published'] ?? NULL) ? $payload['published'] : [];
    foreach (['surface_cells', 'cells'] as $list_key) {
      $list = $published[$list_key] ?? ($payload[$list_key] ?? NULL);
      if (!is_array($list)) {
        continue;
      }
      foreach ($list as $key => $cell) {
        if (!is_array($cell)) {
          continue;
        }
        foreach (['h3_index_res14', 'h3_index', 'h3_cell'] as $field) {
          $value = strtolower(trim((string) ($cell[$field] ?? '')));
          if ($value !== '') {
            $cells["$list_key:$key.$field"] = $value;
          }
        }
      }
    }
    foreach (['room_placements', 'surface_hexes'] as $list_key) {
      $list = $published['aggregate'][$list_key] ?? ($published[$list_key] ?? NULL);
      if (!is_array($list)) {
        continue;
      }
      foreach ($list as $key => $placement) {
        if (!is_array($placement)) {
          continue;
        }
        foreach (['h3_index_res14', 'h3_index', 'hex_h3', 'tactical_hex_id'] as $field) {
          $value = strtolower(trim((string) ($placement[$field] ?? '')));
          if ($value !== '') {
            $cells["$list_key:$key.$field"] = $value;
          }
        }
      }
    }
    $connectors = $published['connectors'] ?? ($payload['connectors'] ?? NULL);
    if (is_array($connectors)) {
      foreach ($connectors as $key => $connector) {
        if (!is_array($connector)) {
          continue;
        }
        foreach (['from_h3_index_res14', 'to_h3_index_res14'] as $field) {
          $value = strtolower(trim((string) ($connector[$field] ?? '')));
          if ($value !== '') {
            $cells["connectors:$key.$field"] = $value;
          }
        }
      }
    }
    $ports = $published['exit_ports'] ?? ($payload['exit_ports'] ?? ($published['aggregate']['exit_ports'] ?? NULL));
    if (is_array($ports)) {
      foreach ($ports as $key => $port) {
        if (!is_array($port)) {
          continue;
        }
        foreach (['h3_index_res14', 'from_h3_index_res14', 'to_h3_index_res14'] as $field) {
          $value = strtolower(trim((string) ($port[$field] ?? '')));
          if ($value !== '') {
            $cells["exit_ports:$key.$field"] = $value;
          }
        }
      }
    }
    return $cells;
  }

  /**
   * Loads a published package payload through the copy service.
   *
   * @return array<string,mixed>|NULL
   *   Decoded package payload, or NULL when the service reports no package.
   */
  private function loadPublishedPackage(string $dungeon_id, string $version): ?array {
    $package = $this->copy->loadPublishedSource(['dungeon_id' => $dungeon_id, 'version_id' => $version]);
    if ($package === NULL) {
      return NULL;
    }
    if (!is_array($package)) {
      throw new \RuntimeException(sprintf('Published district copy package %s has an invalid payload.', $version));
    }
    return $package;
  }

  /**
   * Builds the immutable ledger request for one district job.
   *
   * @return array<string,mixed>
   *   District job ledger request.
   */
  private function jobRequest(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $district,
    string $version,
  ): array {
    return [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'profile_id' => self::JOB_PROFILE_ID,
      'source_kind' => DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY,
      'h3_r10' => $district,
      'source_version_id' => $version,
    ];
  }

  /**
   * Drives one district job through the ledger and dispatcher, returning its
   * contract state.
   *
   * @param array<string,mixed> $row
   *   Discovered district entry.
   *
   * @return array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}
   *   Contract entry.
   */
  private function materialize(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    string $district,
    array $row,
  ): array {
    if ($this->jobs === NULL || $this->dispatcher === NULL) {
      throw new \RuntimeException('native_h3_district_loader_ledger_missing');
    }
    $version = (string) $row['version_id'];
    $package = $row['package'];
    $job_key = $this->jobKey($campaign_id, $world_id, $level_id, $context, $district);
    $request = $this->jobRequest($campaign_id, $world_id, $level_id, $district, $version);

    try {
      $stored = $this->createOrResumeAuthoredJob($request);
    }
    catch (DistrictJobBusyException $exception) {
      return $this->busyEntry($district, $version, $job_key);
    }
    catch (\InvalidArgumentException | \RuntimeException $exception) {
      $message = trim($exception->getMessage());
      return $this->contractEntry(
        self::CONTRACT_FAILED,
        $district,
        $version,
        $job_key,
        $message !== '' ? $message : 'district_job_request_invalid',
      );
    }
    $job = $stored['job'];
    $status = (string) $job['status'];
    $readiness = (string) $job['readiness_status'];
    $should_enqueue = FALSE;

    if ($status === DistrictJobLedger::STATUS_FAILED
      && $readiness !== DistrictJobLedger::READINESS_BLOCKED
      && DistrictJobBusyException::isBusy((string) ($job['last_error'] ?? ''))) {
      // Lock contention must never leave a durable failure: revive the job so
      // the server queue worker retries it.
      try {
        $stored = $this->createOrResumeAuthoredJob($request, TRUE);
        $job = $stored['job'];
        $status = (string) $job['status'];
        $readiness = (string) $job['readiness_status'];
        $should_enqueue = FALSE;
      }
      catch (DistrictJobBusyException $exception) {
        return $this->busyEntry($district, $version, $job_key);
      }
      catch (\InvalidArgumentException | \RuntimeException $exception) {
        $reloaded = $this->jobs->status($campaign_id, $world_id, $level_id, $district);
        if ($reloaded !== NULL) {
          $job = $reloaded;
          $status = (string) $job['status'];
          $readiness = (string) $job['readiness_status'];
        }
      }
      if ($status === DistrictJobLedger::STATUS_FAILED
        && DistrictJobBusyException::isBusy((string) ($job['last_error'] ?? ''))) {
        return $this->busyEntry($district, $version, $job_key);
      }
    }

    if ($status === DistrictJobLedger::STATUS_FAILED && $readiness !== DistrictJobLedger::READINESS_BLOCKED) {
      $last_error = trim((string) ($job['last_error'] ?? ''));
      $message = $last_error !== '' ? $last_error : 'district_job_failed';
      $kind = $this->copyConflictKind($message);
      if ($kind !== NULL) {
        // A copy stopped on a stale or conflicting campaign identity keeps
        // the runtime receipt and reports the uncommitted district as blocked.
        $runtime_id = $this->copy->runtimeDistrictId($package, $campaign_id);
        try {
          $this->jobs->markReady($request, $runtime_id);
        }
        catch (DistrictJobBusyException $exception) {
          return $this->busyEntry($district, $version, $job_key);
        }
        return $this->blockCopyConflict($request, $district, $version, $job_key, $runtime_id, $kind);
      }
      return $this->contractEntry(
        self::CONTRACT_FAILED,
        $district,
        $version,
        $job_key,
        $message,
      );
    }

    $copied_receipt = trim((string) ($job['receipt_ref'] ?? ''));
    if ($status === DistrictJobLedger::STATUS_RUNNING && $copied_receipt === '') {
      return $this->emitState($campaign_id, $world_id, $level_id, $context, $district, self::STATE_COPYING, $version, 'District copy in progress.');
    }

    if ($status === DistrictJobLedger::STATUS_PENDING) {
      // Queued jobs are processed by the server queue worker; read paths never
      // dispatch copies inline.
      if ($should_enqueue) {
        $this->enqueueAuthoredCopy($request);
      }
      return $this->busyEntry($district, $version, $job_key);
    }

    $runtime_id = '';
    $previous_error = NULL;
    if ($status === DistrictJobLedger::STATUS_FAILED) {
      $previous_receipt = trim((string) ($job['receipt_ref'] ?? ''));
      $previous_error = trim((string) ($job['last_error'] ?? ''));
      if ($previous_error === '') {
        $previous_error = NULL;
      }
      if ($previous_receipt === '' || $previous_receipt !== $this->copy->runtimeDistrictId($package, $campaign_id)) {
        $message = 'district_job_receipt_invalid';
        try {
          $this->jobs->markReadyFailed($request, $message);
        }
        catch (DistrictJobBusyException $exception) {
          return $this->busyEntry($district, $version, $job_key);
        }
        return $this->contractEntry(self::CONTRACT_FAILED, $district, $version, $job_key, $message);
      }
      $runtime_id = $previous_receipt;
    }
    elseif ($status === DistrictJobLedger::STATUS_RUNNING) {
      $runtime_id = $copied_receipt;
    }
    else {
      $runtime_id = trim((string) ($job['receipt_ref'] ?? ''));
    }

    if ($runtime_id === '' || $runtime_id !== $this->copy->runtimeDistrictId($package, $campaign_id)) {
      $message = 'district_job_receipt_invalid';
      try {
        $this->jobs->markReadyFailed($request, $message);
      }
      catch (DistrictJobBusyException $exception) {
        return $this->busyEntry($district, $version, $job_key);
      }
      return $this->contractEntry(self::CONTRACT_FAILED, $district, $version, $job_key, $message);
    }

    try {
      $this->emitState($campaign_id, $world_id, $level_id, $context, $district, self::STATE_INDEXED, $version, 'District map, district, anchors, and H3 cells committed.');
      $this->jobs?->markStage($request, DistrictJobLedger::STAGE_INDEXED);
      $this->jobs?->markStage($request, DistrictJobLedger::STAGE_READY);
    }
    catch (\Throwable $exception) {
      if (DistrictJobBusyException::isBusy($exception)) {
        return $this->busyEntry($district, $version, $job_key);
      }
      $blocked = $exception instanceof \RuntimeException && str_starts_with($exception->getMessage(), 'native_h3_district_loader_blocked:');
      $message = trim($blocked
        ? substr($exception->getMessage(), strlen('native_h3_district_loader_blocked:'))
        : $exception->getMessage());
      if ($message === '') {
        $message = 'native_h3_district_loader_failed';
      }

      if ($blocked && isset($previous_error) && $previous_error === $message) {
        return $this->contractEntry(self::CONTRACT_BLOCKED, $district, $version, $job_key, $message);
      }
      try {
        if ($blocked) {
          $this->jobs->markReadyBlocked($request, $message);
        }
        else {
          $this->jobs->markReadyFailed($request, $message);
        }
      }
      catch (DistrictJobBusyException $busy) {
        return $this->busyEntry($district, $version, $job_key);
      }
      return $this->contractEntry($blocked ? self::CONTRACT_BLOCKED : self::CONTRACT_FAILED, $district, $version, $job_key, $message);
    }

    // Ready is recorded only after compile and materialization verification.
    $current = $this->jobs->status($campaign_id, $world_id, $level_id, $district);
    if ($current === NULL || $current['status'] !== DistrictJobLedger::STATUS_READY
      || ($current['readiness_status'] ?? NULL) !== DistrictJobLedger::READINESS_READY
      || ($current['receipt_ref'] ?? NULL) !== $runtime_id) {
      try {
        $this->jobs->markReady($request, $runtime_id);
      }
      catch (DistrictJobBusyException $exception) {
        return $this->busyEntry($district, $version, $job_key);
      }
    }
    $message = 'District ready.';
    $this->emitState($campaign_id, $world_id, $level_id, $context, $district, self::STATE_READY, $version, $message);
    return $this->contractEntry(self::CONTRACT_READY, $district, $version, $job_key, $message);
  }

  /**
   * Submits an authored-copy request to the server queue.
   */
  public function enqueueAuthoredCopy(array $request): bool {
    $item = [
      'kind' => AuthoredDistrictCopyQueueWorker::ITEM_KIND,
      'request' => $request,
    ];
    if ($this->queueSubmission !== NULL) {
      $this->queueSubmission->enqueue($item);
      return TRUE;
    }
    if ($this->queues === NULL) {
      throw new \RuntimeException('native_h3_district_queue_unavailable');
    }
    if (!$this->queues->get(AuthoredDistrictCopyQueueWorker::QUEUE_ID)->createItem($item)) {
      throw new \RuntimeException('native_h3_district_queue_insert_failed');
    }
    return TRUE;
  }

  /**
   * Atomically creates or retries an authored ledger job with its queue item.
   */
  private function createOrResumeAuthoredJob(array $request, bool $retry = FALSE): array {
    if ($this->jobs === NULL) {
      throw new \RuntimeException('native_h3_district_loader_ledger_missing');
    }
    $transaction = $this->database->startTransaction();
    try {
      if ($retry) {
        $this->jobs->retryFailed($request);
      }
      $stored = $this->jobs->createOrResume($request);
      if (($stored['job']['status'] ?? NULL) === DistrictJobLedger::STATUS_PENDING
        && (($stored['created'] ?? FALSE) === TRUE || $retry)) {
        $this->enqueueAuthoredCopy($request);
      }
      unset($transaction);
      return $stored;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Processes one queued authored-copy request.
   */
  public function processQueuedJob(array $request): void {
    if ($this->jobs === NULL || $this->dispatcher === NULL) {
      throw new \RuntimeException('native_h3_district_loader_ledger_missing');
    }
    $stored = $this->jobs->createOrResume($request);
    $job = $stored['job'];
    if ((string) ($job['source_kind'] ?? '') !== DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY
      || (string) ($job['profile_id'] ?? '') !== self::JOB_PROFILE_ID) {
      throw new \InvalidArgumentException('native_h3_district_loader_request_invalid');
    }
    if ((string) $job['status'] !== DistrictJobLedger::STATUS_PENDING) {
      return;
    }
    $campaign_id = (int) $job['campaign_id'];
    $world_id = (string) $job['world_id'];
    $level_id = (int) $job['level_id'];
    $district = (string) $job['h3_r10'];
    $discovered = $this->discover($world_id, $level_id, '', [$district]);
    $row = $discovered[$district] ?? NULL;
    if ($row === NULL) {
      $this->jobs->markFailed($request, 'canonical_district_missing');
      return;
    }
    if (isset($row['blocked'])) {
      $this->jobs->markFailed($request, (string) $row['blocked']);
      return;
    }
    $decoded = json_decode((string) ($job['request_json'] ?? ''), TRUE);
    $pinned = is_array($decoded) ? trim((string) ($decoded['source_version_id'] ?? '')) : '';
    if ($pinned === '' || $pinned !== (string) $row['version_id']) {
      $this->jobs->markFailed($request, 'canonical_district_version_changed');
      return;
    }
    $context = (string) $row['map_context_id'];
    $this->emitState(
      $campaign_id,
      $world_id,
      $level_id,
      $context,
      $district,
      self::STATE_COPYING,
      (string) $row['version_id'],
      'District copy queued.',
    );
    $this->dispatcher->dispatch(
      $request,
      $row['package'],
      [
        'package' => $row['package'],
        'timestamp' => $this->now(),
        'defer_ready' => TRUE,
      ],
    );
  }

  /**
   * Re-enqueues pending authored-copy jobs whose queue item was lost.
   */
  public function drainPendingAuthoredCopies(int $limit = 25): int {
    if ($this->jobs === NULL || $this->queues === NULL) {
      return 0;
    }
    $count = 0;
    foreach ($this->jobs->pendingJobsBySourceKind(DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY, $limit) as $row) {
      $request = json_decode((string) ($row['request_json'] ?? ''), TRUE);
      if (!is_array($request) || $request === []) {
        continue;
      }
      if ($this->enqueueAuthoredCopy($request)) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Builds a loading entry for queued work or transient lock contention.
   *
   * @return array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}
   *   Contract entry.
   */
  private function busyEntry(string $district, string $version, string $job_key): array {
    return $this->contractEntry(
      self::CONTRACT_LOADING,
      $district,
      $version,
      $job_key,
      DistrictJobBusyException::MESSAGE,
    );
  }

  /**
   * Classifies a copy error caused by a conflicting campaign identity.
   *
   * @return string|null
   *   Conflict kind, or NULL for ordinary copy failures.
   */
  private function copyConflictKind(string $message): ?string {
    if ($message === '' || str_contains($message, 'materialization_stale:')) {
      return NULL;
    }
    if (str_starts_with($message, 'published_district_copy_verification_failed:')) {
      $detail = substr($message, strlen('published_district_copy_verification_failed:'));
      return str_starts_with($detail, 'map_not_committed') ? 'map_not_committed' : 'district_not_committed';
    }
    if (str_starts_with($message, 'campaign_district_copy_source_mismatch')
      || str_starts_with($message, 'campaign_district_copy_missing:')
      || preg_match('/^Campaign \d+ copied district \S+ does not match source /', $message) === 1
      || preg_match('/^Campaign \d+ has ambiguous district H3 identity /', $message) === 1) {
      return 'map_not_committed';
    }
    return NULL;
  }

  /**
   * Records a copy conflict as a durable blocked state retaining the receipt.
   *
   * @return array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}
   *   Contract entry.
   */
  private function blockCopyConflict(
    array $request,
    string $district,
    string $version,
    string $job_key,
    string $runtime_id,
    string $kind,
  ): array {
    $message = $kind . ':' . $runtime_id;
    try {
      $this->jobs->markReadyBlocked($request, $message);
    }
    catch (DistrictJobBusyException $exception) {
      return $this->busyEntry($district, $version, $job_key);
    }
    return $this->contractEntry(self::CONTRACT_BLOCKED, $district, $version, $job_key, $message);
  }

  /**
   * Verifies campaign map, district, state, anchors, and cells are committed.
   *
   * @param array<string,mixed> $package
   *   Published copy package.
   */
  private function assertIndexed(
    int $campaign_id,
    string $runtime_id,
    array $package,
    string $world_id,
    int $level_id,
    string $context,
    string $district,
  ): void {
    $maps = array_map(static fn($r) => (array) $r, $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_id)
      ->execute()
      ->fetchAll());
    if (count($maps) !== 1
      || (string) $maps[0]['source_dungeon_id'] !== (string) $package['source_dungeon_id']
      || (string) $maps[0]['world_id'] !== $world_id
      || (int) $maps[0]['level_id'] !== $level_id
      || (string) $maps[0]['map_context_id'] !== $context) {
      throw new \RuntimeException('native_h3_district_loader_blocked:map_not_committed:' . $runtime_id);
    }
    if ($this->countRows($campaign_id, 'dc_campaign_districts', 'room_id', $runtime_id) !== 1) {
      throw new \RuntimeException('native_h3_district_loader_blocked:district_not_committed:' . $runtime_id);
    }
    if ($this->countRows($campaign_id, 'dc_campaign_district_states', 'room_id', $runtime_id) !== 1) {
      throw new \RuntimeException('native_h3_district_loader_blocked:state_not_committed:' . $runtime_id);
    }
    $entry_h3 = strtolower(trim((string) $package['entry_h3_index_res14']));
    $anchors = (int) $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->condition('dungeon_id', $runtime_id)
      ->condition('room_id', $runtime_id)
      ->condition('h3_resolution', 14)
      ->condition('h3_index', $entry_h3)
      ->countQuery()
      ->execute()
      ->fetchField();
    if ($anchors !== 1) {
      throw new \RuntimeException('native_h3_district_loader_blocked:anchor_not_committed:' . $runtime_id);
    }
    $hexes = $package['room_row']['layout_data']['hexes'] ?? NULL;
    if (!is_array($hexes) || $hexes === []) {
      throw new \RuntimeException('native_h3_district_loader_blocked:cells_not_committed:' . $runtime_id);
    }
    $expected_h3 = [];
    foreach ($hexes as $hex) {
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
        throw new \RuntimeException('native_h3_district_loader_blocked:cells_not_committed:' . $runtime_id);
      }
      $expected_h3[$h3] = TRUE;
    }
    $rows = array_map(static fn($r) => (array) $r, $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_resolution', 'h3_index', 'h3_chunk_res11', 'cell_role'])
      ->condition('dungeon_id', $runtime_id)
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14)
      ->execute()
      ->fetchAll());
    if (count($rows) !== count($expected_h3)) {
      throw new \RuntimeException('native_h3_district_loader_blocked:cells_not_committed:' . $runtime_id);
    }
    foreach ($rows as $cell) {
      $h3 = (string) $cell['h3_index'];
      if ((int) $cell['h3_resolution'] !== 14
        || !isset($expected_h3[$h3])
        || (string) $cell['h3_chunk_res11'] !== H3SpatialHelper::h3CellCenterIndex($h3, 11)) {
        throw new \RuntimeException('native_h3_district_loader_blocked:cells_not_committed:' . $runtime_id);
      }
    }
  }

  private function countRows(int $campaign_id, string $table, string $column, string $value): int {
    return (int) $this->database->select($table, 't')
      ->condition('campaign_id', $campaign_id)
      ->condition($column, $value)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Materializes canonical connectors applicable to the materialized district.
   *
   * @param array<string,mixed> $package
   *   Published copy package.
   */
  private function materializeConnectors(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    array $package,
    string $runtime_id,
  ): bool {
    $rows = $this->applicableCanonicalConnectors($campaign_id, $world_id, $level_id, $context, (string) $package['source_dungeon_id'], $runtime_id);
    if ($rows === []) {
      return TRUE;
    }
    $candidate_sources = [];
    foreach ($rows as $row) {
      $candidate_sources[(string) $row['dungeon_id']] = TRUE;
      $candidate_sources[(string) $row['to_dungeon_id']] = TRUE;
    }
    $runtime_by_source = $this->runtimeBySource($campaign_id, $world_id, array_keys($candidate_sources));
    foreach ($rows as $row) {
      $endpoints = $this->materializeConnectorEndpoints($campaign_id, $row, $runtime_by_source, $world_id, $level_id, $context);
      if ($endpoints === NULL) {
        throw new \RuntimeException('native_h3_district_loader_blocked:connector_endpoint_not_materialized:' . (string) $row['connection_id']);
      }
      if (isset($endpoints[self::ENDPOINT_PENDING])) {
        return FALSE;
      }
      $from_source = (string) $row['dungeon_id'];
      $to_source = (string) $row['to_dungeon_id'];
      $this->connectors->assertInterDistrictH3Adjacency($row);
      $this->connectors->saveCampaignConnector($campaign_id, [
        'connection_id' => (string) $row['connection_id'],
        'dungeon_id' => $endpoints[$from_source],
        'to_dungeon_id' => $endpoints[$to_source],
        'world_id' => $world_id,
        'from_level_id' => (int) $row['from_level_id'],
        'to_level_id' => (int) $row['to_level_id'],
        'from_room_id' => $endpoints[$from_source],
        'to_room_id' => $endpoints[$to_source],
        'from_hex_q' => (int) $row['from_hex_q'],
        'from_hex_r' => (int) $row['from_hex_r'],
        'to_hex_q' => (int) $row['to_hex_q'],
        'to_hex_r' => (int) $row['to_hex_r'],
        'from_h3_index_res14' => (string) $row['from_h3_index_res14'],
        'to_h3_index_res14' => (string) $row['to_h3_index_res14'],
        'direction' => (string) ($row['direction'] ?? 'bidirectional'),
        'kind' => (string) $row['kind'],
        'state' => (string) ($row['default_state'] ?? 'open'),
        'trap_data' => $this->decodeJsonField($row['trap_data'] ?? NULL),
        'lock_data' => $this->decodeJsonField($row['lock_data'] ?? NULL),
        'requirements_data' => $this->decodeJsonField($row['requirements_data'] ?? NULL),
        'description' => (string) ($row['description'] ?? ''),
        'travel_cost' => (int) ($row['travel_cost'] ?? 0),
        'is_discovered_default' => (int) ($row['is_discovered_default'] ?? 1),
      ]);
    }
    return TRUE;
  }

  /**
   * Ensures both connector endpoints are materialized canonical districts.
   *
   * @param array<string,mixed> $row
   *   Canonical connector row.
   * @param array<string,string> $runtime_by_source
   *   Known runtime district ids keyed by source dungeon id.
   *
   * @return array<string,string>|NULL
   *   Endpoint runtime ids keyed by source dungeon id, or NULL when the
   *   endpoint cannot be materialized from its published district package.
   */
  private function materializeConnectorEndpoints(
    int $campaign_id,
    array $row,
    array $runtime_by_source,
    string $world_id,
    int $level_id,
    string $context,
  ): ?array {
    $endpoints = [];
    foreach (['dungeon_id' => 'from_level_id', 'to_dungeon_id' => 'to_level_id'] as $column => $level_column) {
      $source = (string) $row[$column];
      $source_level = (int) $row[$level_column];
      $source_context = $source_level === $level_id ? $context : NULL;
      if (isset($runtime_by_source[$source])) {
        $maps = array_map(static fn($r) => (array) $r, $this->database->select('dc_campaign_maps', 'm')
          ->fields('m', ['source_dungeon_id', 'world_id', 'level_id', 'map_context_id'])
          ->condition('dungeon_id', $runtime_by_source[$source])
          ->range(0, 2)
          ->execute()
          ->fetchAll());
        if ($source_context === NULL && count($maps) === 1) {
          $source_context = (string) $maps[0]['map_context_id'];
        }
        if ($source_context !== NULL && count($maps) === 1
          && (string) $maps[0]['source_dungeon_id'] === $source
          && (string) $maps[0]['world_id'] === $world_id
          && (int) $maps[0]['level_id'] === $source_level
          && (string) $maps[0]['map_context_id'] === $source_context) {
          $endpoints[$source] = $runtime_by_source[$source];
          continue;
        }
      }
      $source_context = $source_context ?? $this->contextForSourcePackage($source, $world_id, $source_level);
      if ($source_context === NULL) {
        return NULL;
      }
      $dungeon_rows = array_map(static fn($r) => (array) $r, $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution', 'publication_status'])
        ->condition('dungeon_id', $source)
        ->condition('world_id', $world_id)
        ->condition('level_id', $source_level)
        ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
        ->condition('publication_status', 'published')
        ->condition('published_version_id', '', '<>')
        ->range(0, 2)
        ->execute()
        ->fetchAll());
      if (count($dungeon_rows) !== 1) {
        return NULL;
      }
      $version = trim((string) ($dungeon_rows[0]['published_version_id'] ?? ''));
      $district = strtolower(trim((string) ($dungeon_rows[0]['district_h3'] ?? '')));
      if ($version === '' || !preg_match('/^[0-9a-f]{15}$/D', $district)) {
        return NULL;
      }
      $candidate_row = $dungeon_rows[0] + ['version_id' => $version];
      $payload = $this->loadPublishedPackage($source, $version);
      if (!is_array($payload) || ($payload['kind'] ?? 'district') !== 'district'
        || ($payload['source_dungeon_id'] ?? NULL) !== $source) {
        return NULL;
      }
      $entry_h3 = strtolower(trim((string) ($payload['entry_h3_index_res14'] ?? '')));
      if ($entry_h3 === '' || H3SpatialHelper::h3CellResolution($entry_h3) !== 14
        || H3SpatialHelper::h3CellParent($entry_h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
        return NULL;
      }
      try {
        $context_value = $this->assertPackageIdentity($candidate_row, $payload, $district);
      }
      catch (\RuntimeException) {
        return NULL;
      }
      if ($context_value !== $source_context) {
        return NULL;
      }
      $entry = $this->materialize($campaign_id, $world_id, $source_level, $source_context, $district, [
        'dungeon_id' => $source,
        'version_id' => $version,
        'world_id' => $world_id,
        'level_id' => $source_level,
        'map_context_id' => $context_value,
        'district_id' => $district,
        'entry_h3_index_res14' => $entry_h3,
        'package' => $payload,
      ]);
      if ($entry['state'] === self::CONTRACT_LOADING) {
        return [self::ENDPOINT_PENDING => ''];
      }
      if ($entry['state'] !== self::CONTRACT_READY) {
        return NULL;
      }
      $maps = array_map(static fn($r) => (array) $r, $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('source_dungeon_id', $source)
        ->condition('world_id', $world_id)
        ->condition('level_id', $source_level)
        ->range(0, 2)
        ->execute()
        ->fetchAll());
      if (count($maps) !== 1) {
        return NULL;
      }
      $runtime_by_source[$source] = (string) $maps[0]['dungeon_id'];
      $endpoints[$source] = (string) $maps[0]['dungeon_id'];
    }
    return $endpoints;
  }

  /**
   * Returns the published map context for a source district at one level.
   */
  private function contextForSourcePackage(string $source_dungeon_id, string $world_id, int $level_id): ?string {
    $package = $this->publishedPackageForSource($source_dungeon_id, $world_id, $level_id);
    return $package !== NULL ? (string) $package['map_context_id'] : NULL;
  }

  /**
   * Returns the current published package of a source district at one level.
   *
   * @return array<string,mixed>|NULL
   *   Published package payload, or NULL when the source is not a single
   *   globally unique published district for that world and level.
   */
  private function publishedPackageForSource(string $source_dungeon_id, string $world_id, int $level_id): ?array {
    $rows = array_map(static fn($r) => (array) $r, $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution', 'publication_status'])
      ->condition('dungeon_id', $source_dungeon_id)
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
      ->condition('publication_status', 'published')
      ->condition('published_version_id', '', '<>')
      ->range(0, 2)
      ->execute()
      ->fetchAll());
    if (count($rows) !== 1) {
      return NULL;
    }
    $version = trim((string) ($rows[0]['published_version_id'] ?? ''));
    if ($version === '') {
      return NULL;
    }
    $payload = $this->loadPublishedPackage($source_dungeon_id, $version);
    if (!is_array($payload) || ($payload['kind'] ?? 'district') !== 'district') {
      return NULL;
    }
    $district = strtolower(trim((string) ($rows[0]['district_h3'] ?? '')));
    $entry_h3 = strtolower(trim((string) ($payload['entry_h3_index_res14'] ?? '')));
    if (!preg_match('/^[0-9a-f]{15}$/D', $district) || $entry_h3 === ''
      || H3SpatialHelper::h3CellParent($entry_h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district) {
      return NULL;
    }
    try {
      $this->assertPackageIdentity($rows[0] + ['version_id' => $version], $payload, $district);
    }
    catch (\RuntimeException) {
      return NULL;
    }
    return $payload;
  }

  /**
   * Lists canonical connectors applicable to one materialized source district.
   *
   * A connector applies when its canonical row targets this world and both
   * endpoints are materialized runtime districts, and the other endpoint is in
   * the requested level/context scope (or is the level-adjacent endpoint of a
   * vertical stairs connector).
   *
   * @return array<int,array<string,mixed>>
   *   Canonical rows augmented with `runtime_by_source`.
   */
  private function applicableCanonicalConnectors(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    string $source_dungeon_id,
    string $runtime_id,
  ): array {
    $result = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('world_id', $world_id)
      ->isNotNull('to_dungeon_id')
      ->condition('to_dungeon_id', '', '<>')
      ->condition($this->database->condition('OR')
        ->condition('dungeon_id', $source_dungeon_id)
        ->condition('to_dungeon_id', $source_dungeon_id))
      ->orderBy('connection_id')
      ->execute();
    $rows = [];
    while (($row = $result->fetchAssoc()) !== FALSE) {
      if (trim((string) $row['to_dungeon_id']) === '') {
        continue;
      }
      $rows[] = $row;
    }
    if ($rows === []) {
      return [];
    }

    $candidate_sources = [];
    foreach ($rows as $row) {
      $candidate_sources[(string) $row['dungeon_id']] = TRUE;
      $candidate_sources[(string) $row['to_dungeon_id']] = TRUE;
    }
    $runtime_by_source = $this->runtimeBySource($campaign_id, $world_id, array_keys($candidate_sources));
    $applicable = [];
    foreach ($rows as $row) {
      $from_source = (string) $row['dungeon_id'];
      $to_source = (string) $row['to_dungeon_id'];
      $other_source = $from_source === $source_dungeon_id ? $to_source : $from_source;
      if (!$this->connectorEndpointInScope($row, $from_source, $other_source, $world_id, $level_id, $context, $runtime_by_source)) {
        continue;
      }
      $applicable[] = $row + ['runtime_by_source' => $runtime_by_source];
    }
    return $applicable;
  }

  /**
   * Checks whether a canonical connector belongs to the requested level scope.
   *
   * @param array<string,mixed> $row
   *   Canonical connector row.
   * @param array<string,string> $runtime_by_source
   *   Runtime district ids keyed by source dungeon id.
   */
  private function connectorEndpointInScope(
    array $row,
    string $from_source,
    string $to_source,
    string $world_id,
    int $level_id,
    string $context,
    array $runtime_by_source,
  ): bool {
    if (trim((string) ($row['world_id'] ?? '')) !== $world_id) {
      return FALSE;
    }
    $levels = [(int) $row['from_level_id'], (int) $row['to_level_id']];
    if (abs($levels[0] - $levels[1]) === 1 && in_array($level_id, $levels, TRUE)) {
      return TRUE;
    }
    if (isset($runtime_by_source[$to_source])) {
      return $this->mapRowMatchesScope($runtime_by_source[$to_source], $world_id, $level_id, $context, $to_source);
    }
    return $this->publishedPackageMatchesScope($to_source, $world_id, $level_id, $context);
  }

  /**
   * Checks whether the current published package of a source matches the scope.
   */
  private function publishedPackageMatchesScope(string $source, string $world_id, int $level_id, string $context): bool {
    $package = $this->publishedPackageForSource($source, $world_id, $level_id);
    return $package !== NULL && (string) $package['map_context_id'] === $context;
  }

  /**
   * Checks whether a materialized runtime district matches the requested scope.
   *
   * @param array<string,string> $runtime_by_source
   *   Runtime district ids keyed by source dungeon id.
   */
  private function mapRowMatchesScope(
    string $runtime_id,
    string $world_id,
    int $level_id,
    string $context,
    string $source_dungeon_id,
  ): bool {
    $map = array_map(static fn($r) => (array) $r, $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['source_dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('dungeon_id', $runtime_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll());
    if (count($map) !== 1) {
      return FALSE;
    }
    return (string) $map[0]['source_dungeon_id'] === $source_dungeon_id
      && (string) $map[0]['world_id'] === $world_id
      && (int) $map[0]['level_id'] === $level_id
      && (string) $map[0]['map_context_id'] === $context;
  }

  /**
   * Maps source dungeon ids to their single runtime district in the campaign.
   *
   * @param array<int,string> $source_ids
   *   Source dungeon ids.
   *
   * @return array<string,string>
   *   Runtime district ids keyed by source dungeon id.
   */
  private function runtimeBySource(int $campaign_id, string $world_id, array $source_ids): array {
    $result = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', $world_id)
      ->condition('source_dungeon_id', $source_ids, 'IN')
      ->execute();
    $runtime_by_source = [];
    while (($map = $result->fetchAssoc()) !== FALSE) {
      $source_id = trim((string) ($map['source_dungeon_id'] ?? ''));
      $runtime_id = (string) $map['dungeon_id'];
      if ($source_id === '') {
        continue;
      }
      if (isset($runtime_by_source[$source_id]) && $runtime_by_source[$source_id] !== $runtime_id) {
        throw new \RuntimeException(sprintf('Campaign %d has ambiguous runtime map for source district %s.', $campaign_id, $source_id));
      }
      $runtime_by_source[$source_id] = $runtime_id;
    }
    return $runtime_by_source;
  }

  /**
   * Verifies READY preconditions: all rows committed and applicable connectors present.
   *
   * @param array<string,mixed> $package
   *   Published copy package.
   */
  private function assertReady(
    int $campaign_id,
    string $runtime_id,
    array $package,
    string $world_id,
    int $level_id,
    string $context,
    string $district,
  ): void {
    $this->assertIndexed($campaign_id, $runtime_id, $package, $world_id, $level_id, $context, $district);
    foreach ($this->applicableCanonicalConnectors($campaign_id, $world_id, $level_id, $context, (string) $package['source_dungeon_id'], $runtime_id) as $row) {
      $connection_id = (string) $row['connection_id'];
      $found = (int) $this->database->select('dc_campaign_connections', 'cc')
        ->condition('campaign_id', $campaign_id)
        ->condition('connection_id', $connection_id)
        ->countQuery()
        ->execute()
        ->fetchField();
      if ($found !== 1) {
        throw new \RuntimeException('native_h3_district_loader_blocked:connector_not_committed:' . $connection_id);
      }
    }
  }

  /**
   * Builds one contract entry.
   *
   * @return array{state:string,district_id:string,version:?string,job_key:string,retryAfter:?int,message:string}
   *   Contract entry.
   */
  private function contractEntry(
    string $state,
    string $district_id,
    ?string $version,
    string $job_key,
    string $message,
  ): array {
    $retry_after = NULL;
    if ($state === self::CONTRACT_LOADING || $state === self::CONTRACT_BLOCKED) {
      $retry_after = self::BLOCKED_RETRY_AFTER;
    }
    return [
      'state' => $state,
      'district_id' => $district_id,
      'version' => $version,
      'job_key' => $job_key,
      'retryAfter' => $retry_after,
      'message' => $message,
    ];
  }

  /**
   * Validates the requested materialization identity.
   *
   * @return array{0:int,1:string,2:int,3:string}
   *   Normalized identity tuple.
   */
  private function assertIdentity(int $campaign_id, string $world_id, int $level_id, string $context, bool $allow_empty_context = FALSE): array {
    $world_id = trim($world_id);
    $context = trim($context);
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('native_h3_district_loader_campaign_invalid');
    }
    if ($world_id === '') {
      throw new \InvalidArgumentException('native_h3_district_loader_world_invalid');
    }
    if ($level_id < 0) {
      throw new \InvalidArgumentException('native_h3_district_loader_level_invalid');
    }
    if ($context === '' && !$allow_empty_context) {
      throw new \InvalidArgumentException('native_h3_district_loader_context_invalid');
    }
    return [$campaign_id, $world_id, $level_id, $context];
  }

  /**
   * Normalizes an R10 district id or R11 chunk id to its R10 district id.
   */
  private function normalizeDistrictId(mixed $chunk): string {
    if (!is_string($chunk)) {
      throw new \InvalidArgumentException('native_h3_district_loader_requested_chunk_invalid');
    }
    $value = strtolower(trim($chunk));
    if (!preg_match('/^[0-9a-f]{15}$/D', $value)) {
      throw new \InvalidArgumentException('native_h3_district_loader_requested_chunk_invalid');
    }
    $resolution = H3SpatialHelper::h3CellResolution($value);
    if ($resolution === H3SpatialHelper::DISTRICT_RESOLUTION) {
      return $value;
    }
    if ($resolution === 11) {
      return H3SpatialHelper::h3CellParent($value, H3SpatialHelper::DISTRICT_RESOLUTION);
    }
    throw new \InvalidArgumentException('native_h3_district_loader_requested_chunk_invalid');
  }

  private function decodeJsonField(mixed $value): mixed {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    if (is_array($value)) {
      return $value;
    }
    $decoded = json_decode((string) $value, TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

  private function now(): int {
    return $this->time !== NULL ? $this->time->getCurrentTime() : time();
  }

}
