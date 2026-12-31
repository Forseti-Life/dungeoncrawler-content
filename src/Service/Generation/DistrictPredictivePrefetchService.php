<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Plans bounded H3 R10 district prefetch and enqueues its urgency tiers.
 *
 * The planner is pure: it reads no state and performs no writes. The narrow
 * integration methods only enqueue or adjust urgency on the district job
 * ledger. They never dispatch workers or generate content.
 */
final class DistrictPredictivePrefetchService {

  public const PLAN_SCHEMA = 'district_predictive_prefetch_plan_v1';
  public const MIN_RINGS = 1;
  public const MAX_RINGS = 2;

  public const TIER_READY_REQUIRED = 'ready-required';
  public const TIER_IMMEDIATE = 'immediate';
  public const TIER_PREDICTIVE = 'predictive';
  public const TIER_COLD = 'cold';
  public const TIERS = [
    self::TIER_READY_REQUIRED,
    self::TIER_IMMEDIATE,
    self::TIER_PREDICTIVE,
    self::TIER_COLD,
  ];

  public const ACTION_SKIP = 'skip';
  public const ACTION_ENQUEUE = 'enqueue';
  public const ACTION_UPDATE_URGENCY = 'update_urgency';

  public const TIER_URGENCIES = [
    self::TIER_READY_REQUIRED => DistrictJobLedger::URGENCY_IMMEDIATE,
    self::TIER_IMMEDIATE => DistrictJobLedger::URGENCY_IMMEDIATE,
    self::TIER_PREDICTIVE => DistrictJobLedger::URGENCY_NORMAL,
    self::TIER_COLD => DistrictJobLedger::URGENCY_LOW,
  ];

  public const BLOCKER_SOURCE_NOT_READY = 'district_prefetch_source_not_ready';

  private const TIER_RANKS = [
    self::TIER_READY_REQUIRED => 0,
    self::TIER_IMMEDIATE => 1,
    self::TIER_PREDICTIVE => 2,
    self::TIER_COLD => 3,
  ];

  private const TEMPLATE_FIELDS = [
    'campaign_id',
    'world_id',
    'level_id',
    'profile_id',
    'profile',
    'source_kind',
    'seed',
    'private_policy',
  ];

  public function __construct(
    private readonly DistrictJobLedger $districtJobs,
    private readonly ?DistrictGenerationQueueDispatcherInterface $queueDispatcher = NULL,
    private readonly ?Connection $database = NULL,
  ) {}

  /**
   * Builds a deterministic prefetch plan for one R10 origin.
   *
   * @param string $origin_h3_r10
   *   Canonical H3 R10 cell the player currently occupies.
   * @param int $rings
   *   One or two H3 rings (ring 1 immediate, ring 2 predictive).
   * @param list<string> $required_h3_r10
   *   Additional R10 cells required to be ready (for example traversed cells).
   * @param array<string, array<string, mixed>|string> $existing
   *   Known ledger rows or statuses keyed by R10; cells outside the planned
   *   rings are classified cold.
   *
   * @return array<string, mixed>
   *   Plain plan structure with entries, counts, and the origin identity.
   */
  public function plan(
    string $origin_h3_r10,
    int $rings = self::MAX_RINGS,
    array $required_h3_r10 = [],
    array $existing = [],
  ): array {
    if ($rings < self::MIN_RINGS || $rings > self::MAX_RINGS) {
      throw new \InvalidArgumentException('district_prefetch_rings_invalid');
    }
    $origin = $this->normalizeH3R10($origin_h3_r10, 'district_prefetch_origin_invalid');
    if (!array_is_list($required_h3_r10)) {
      throw new \InvalidArgumentException('district_prefetch_required_invalid');
    }
    $required = [$origin => TRUE];
    foreach ($required_h3_r10 as $cell) {
      if (!is_string($cell)) {
        throw new \InvalidArgumentException('district_prefetch_required_invalid');
      }
      $required[$this->normalizeH3R10($cell, 'district_prefetch_required_invalid')] = TRUE;
    }
    $rows = $this->normalizeExisting($existing);

    $distance = [$origin => 0];
    for ($radius = 1; $radius <= $rings; $radius++) {
      foreach (H3SpatialHelper::h3GridDisk($origin, $radius) as $cell) {
        if (!isset($distance[$cell])) {
          $distance[$cell] = $radius;
        }
      }
    }

    $cell_set = [];
    foreach (array_keys($distance) as $cell) {
      $cell_set[$cell] = TRUE;
    }
    foreach (array_keys($required) as $cell) {
      $cell_set[$cell] = TRUE;
    }
    foreach (array_keys($rows) as $cell) {
      if (!isset($cell_set[$cell])) {
        $cell_set[$cell] = TRUE;
      }
    }
    $cells = array_keys($cell_set);
    sort($cells, SORT_STRING);

    $entries = [];
    foreach ($cells as $cell) {
      $row = $rows[$cell] ?? NULL;
      $status = is_array($row) ? (is_string($row['status'] ?? NULL) ? $row['status'] : NULL) : NULL;
      $ready = $status === DistrictJobLedger::STATUS_READY;
      $tier = $this->classifyTier($cell, $required, $distance);
      $urgency = self::TIER_URGENCIES[$tier];
      if ($tier === self::TIER_COLD) {
        $action = $row === NULL || $ready ? self::ACTION_SKIP : self::ACTION_UPDATE_URGENCY;
      }
      else {
        $action = $ready ? self::ACTION_SKIP : self::ACTION_ENQUEUE;
      }
      $entries[] = [
        'h3_r10' => $cell,
        'ring' => $distance[$cell] ?? NULL,
        'tier' => $tier,
        'urgency' => $urgency,
        'action' => $action,
        'existing' => $row !== NULL,
        'status' => $status,
        'ready' => $ready,
      ];
    }

    usort($entries, static function (array $left, array $right): int {
      return [self::TIER_RANKS[$left['tier']], $left['ring'] ?? 99, $left['h3_r10']]
        <=> [self::TIER_RANKS[$right['tier']], $right['ring'] ?? 99, $right['h3_r10']];
    });

    $counts = ['total' => count($entries)];
    foreach (self::TIERS as $tier) {
      $counts[$tier] = 0;
    }
    foreach ($entries as $entry) {
      $counts[$entry['tier']]++;
    }
    $required_list = array_keys($required);
    sort($required_list, SORT_STRING);

    return [
      'schema' => self::PLAN_SCHEMA,
      'origin_h3_r10' => $origin,
      'rings' => $rings,
      'required_h3_r10' => $required_list,
      'entries' => $entries,
      'counts' => $counts,
    ];
  }

  /**
   * Enqueues or adjusts urgency for a plan produced by plan().
   *
   * Existing job rows retain their immutable request material; a base request
   * template is used only for cells with no existing row. Cold cells are never
   * newly created.
   *
   * @param array<string, mixed> $plan
   *   Plan returned by plan().
   * @param array<string, mixed> $base_request
   *   Request template with campaign/world/level/profile/source_kind.
   *
   * @return array<string, int|list<array<string, mixed>>>
   *   Counts and per-cell outcomes.
   */
  public function enqueuePlan(array $plan, array $base_request): array {
    $this->assertPlan($plan);
    $summary = [
      'processed' => 0,
      'created' => 0,
      'updated' => 0,
      'skipped' => 0,
      'results' => [],
    ];
    $template = NULL;

    foreach ($plan['entries'] as $entry) {
      if (!is_array($entry) || !isset($entry['h3_r10'], $entry['tier'], $entry['urgency'], $entry['action'])) {
        throw new \InvalidArgumentException('district_prefetch_plan_invalid');
      }
      $h3 = $this->normalizeH3R10((string) $entry['h3_r10'], 'district_prefetch_plan_invalid');
      $action = (string) $entry['action'];
      if ($action === self::ACTION_SKIP) {
        $summary['skipped']++;
        continue;
      }
      if ($action !== self::ACTION_ENQUEUE && $action !== self::ACTION_UPDATE_URGENCY) {
        throw new \InvalidArgumentException('district_prefetch_plan_invalid');
      }

      $campaign_id = (int) ($base_request['campaign_id'] ?? 0);
      $world_id = (string) ($base_request['world_id'] ?? '');
      $level_id = (int) ($base_request['level_id'] ?? 0);
      if ($campaign_id <= 0 || $world_id === '' || $world_id !== trim($world_id)) {
        throw new \InvalidArgumentException('district_prefetch_request_invalid');
      }
      $row = $this->districtJobs->status($campaign_id, $world_id, $level_id, $h3);
      if ($action === self::ACTION_UPDATE_URGENCY) {
        if ($row === NULL) {
          $summary['skipped']++;
          continue;
        }
        $this->districtJobs->updateUrgency(
          $this->requestFromRow($row, (string) $entry['urgency']),
          (string) $entry['urgency'],
        );
        $summary['processed']++;
        $summary['updated']++;
        $summary['results'][] = [
          'h3_r10' => $h3,
          'tier' => (string) $entry['tier'],
          'urgency' => (string) $entry['urgency'],
          'action' => $action,
          'created' => FALSE,
        ];
        continue;
      }

      if ($row !== NULL) {
        if ((string) ($row['status'] ?? '') === DistrictJobLedger::STATUS_READY) {
          $summary['skipped']++;
          continue;
        }
        $request = $this->requestFromRow($row, (string) $entry['urgency']);
        $created = $this->districtJobs->createOrResume($request)['created'];
      }
      else {
        $forest_prefetch = ($base_request['profile_id'] ?? NULL) === ForestCaveDistrictQueue::PROFILE_ID
          && ($base_request['source_kind'] ?? NULL) === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE;
        if (!$forest_prefetch && $level_id === 0) {
          $summary['skipped']++;
          continue;
        }
        if ($template === NULL) {
          $template = $this->normalizeTemplate($base_request);
        }
        $request = $template;
        $request['h3_r10'] = $h3;
        unset($request['h3_r8']);
        $request['urgency'] = (string) $entry['urgency'];
        if ($forest_prefetch) {
          if ($this->database === NULL || $this->queueDispatcher === NULL) {
            throw new \LogicException('district_generation_queue_dispatcher_unavailable');
          }
          $transaction = $this->database->startTransaction();
          try {
            $result = $this->districtJobs->createOrResume($request);
            $created = $result['created'];
            if ($created) {
              $this->queueDispatcher->enqueue($result['job']);
            }
            unset($transaction);
          }
          catch (\Throwable $exception) {
            $transaction->rollBack();
            throw $exception;
          }
        }
        else {
          $result = $this->districtJobs->createOrResume($request);
          $created = $result['created'];
        }
      }
      $summary['processed']++;
      if ($created) {
        $summary['created']++;
      }
      else {
        $summary['updated']++;
      }
      $summary['results'][] = [
        'h3_r10' => $h3,
        'tier' => (string) $entry['tier'],
        'urgency' => (string) $entry['urgency'],
        'action' => $action,
        'created' => $created,
      ];
    }

    return $summary;
  }

  /**
   * Plans and enqueues predictive prefetch after confirmed R14 movement.
   *
   * The entered (last) R10 district must already be ready; otherwise no write
   * occurs and a blocker is returned. Only ready traversed districts seed
   * prefetch rings.
   *
   * @param list<string> $path_r14
   *   Confirmed R14 traversal cells in movement order.
   *
   * @return array<string, mixed>
   *   Plan, execution summary, and blocker state.
   */
  public function prefetchAfterMovement(
    int $campaign_id,
    string $world_id,
    int $level_id,
    array $path_r14,
    int $rings = self::MAX_RINGS,
  ): array {
    if ($rings < self::MIN_RINGS || $rings > self::MAX_RINGS) {
      throw new \InvalidArgumentException('district_prefetch_rings_invalid');
    }
    if ($path_r14 === [] || !array_is_list($path_r14)) {
      throw new \InvalidArgumentException('district_prefetch_path_invalid');
    }
    $traversed = [];
    foreach ($path_r14 as $cell) {
      if (!is_string($cell) || !preg_match('/^[0-9a-f]{15}$/D', $cell)
        || H3SpatialHelper::h3CellResolution($cell) !== 14) {
        throw new \InvalidArgumentException('district_prefetch_path_invalid');
      }
      $district = H3SpatialHelper::h3CellParent($cell, 10);
      if (!in_array($district, $traversed, TRUE)) {
        $traversed[] = $district;
      }
    }
    $current = $traversed[count($traversed) - 1];

    $traversed_rows = [];
    foreach ($traversed as $district) {
      $traversed_rows[$district] = $this->districtJobs->status($campaign_id, $world_id, $level_id, $district);
    }
    $current_row = $traversed_rows[$current] ?? NULL;
    if ($current_row === NULL || (string) ($current_row['status'] ?? '') !== DistrictJobLedger::STATUS_READY) {
      return $this->blockedResult($current, $rings);
    }

    $ready_sources = [];
    foreach ($traversed as $district) {
      $row = $traversed_rows[$district] ?? NULL;
      if ($row !== NULL && (string) ($row['status'] ?? '') === DistrictJobLedger::STATUS_READY) {
        $ready_sources[] = $district;
      }
    }

    $merged = [];
    foreach ($ready_sources as $source) {
      $disk = H3SpatialHelper::h3GridDisk($source, $rings);
      $existing = $traversed_rows;
      foreach ($disk as $cell) {
        if (!array_key_exists($cell, $existing)) {
          $existing[$cell] = $this->districtJobs->status($campaign_id, $world_id, $level_id, $cell);
        }
      }
      $source_plan = $this->plan($source, $rings, $traversed, $existing);
      foreach ($source_plan['entries'] as $entry) {
        $cell = $entry['h3_r10'];
        if (!isset($merged[$cell])
          || self::TIER_RANKS[$entry['tier']] < self::TIER_RANKS[$merged[$cell]['tier']]
          || (self::TIER_RANKS[$entry['tier']] === self::TIER_RANKS[$merged[$cell]['tier']]
            && ($entry['ring'] ?? 99) < ($merged[$cell]['ring'] ?? 99))) {
          $merged[$cell] = $entry;
        }
      }
    }

    $entries = array_values($merged);
    usort($entries, static function (array $left, array $right): int {
      return [self::TIER_RANKS[$left['tier']], $left['ring'] ?? 99, $left['h3_r10']]
        <=> [self::TIER_RANKS[$right['tier']], $right['ring'] ?? 99, $right['h3_r10']];
    });
    $counts = ['total' => count($entries)];
    foreach (self::TIERS as $tier) {
      $counts[$tier] = 0;
    }
    foreach ($entries as $entry) {
      $counts[$entry['tier']]++;
    }
    $required = $traversed;
    sort($required, SORT_STRING);
    $plan = [
      'schema' => self::PLAN_SCHEMA,
      'origin_h3_r10' => $current,
      'rings' => $rings,
      'required_h3_r10' => $required,
      'entries' => $entries,
      'counts' => $counts,
    ];
    $execution = $this->enqueuePlan($plan, $this->sourceTemplate($current_row));

    return [
      'status' => 'planned',
      'blocker' => NULL,
      'current_h3_r10' => $current,
      'rings' => $rings,
      'plan' => $plan,
      'entries' => $entries,
      'counts' => $counts,
      'processed' => $execution['processed'],
      'created' => $execution['created'],
      'updated' => $execution['updated'],
      'skipped' => $execution['skipped'],
      'results' => $execution['results'],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function blockedResult(string $current, int $rings): array {
    $counts = ['total' => 0];
    foreach (self::TIERS as $tier) {
      $counts[$tier] = 0;
    }
    return [
      'status' => 'blocked',
      'blocker' => self::BLOCKER_SOURCE_NOT_READY,
      'current_h3_r10' => $current,
      'rings' => $rings,
      'plan' => NULL,
      'entries' => [],
      'counts' => $counts,
      'processed' => 0,
      'created' => 0,
      'updated' => 0,
      'skipped' => 0,
      'results' => [],
    ];
  }

  /**
   * @param array<string, bool> $required
   * @param array<string, int> $distance
   */
  private function classifyTier(string $cell, array $required, array $distance): string {
    if (isset($required[$cell])) {
      return self::TIER_READY_REQUIRED;
    }
    return match ($distance[$cell] ?? NULL) {
      1 => self::TIER_IMMEDIATE,
      2 => self::TIER_PREDICTIVE,
      default => self::TIER_COLD,
    };
  }

  /**
   * @param array<string, array<string, mixed>|string> $existing
   *
   * @return array<string, array<string, mixed>>
   */
  private function normalizeExisting(array $existing): array {
    if (!is_array($existing)) {
      throw new \InvalidArgumentException('district_prefetch_existing_invalid');
    }
    $normalized = [];
    foreach ($existing as $cell => $row) {
      if (!is_string($cell)) {
        throw new \InvalidArgumentException('district_prefetch_existing_invalid');
      }
      $cell = $this->normalizeH3R10($cell, 'district_prefetch_existing_invalid');
      if (is_string($row)) {
        $normalized[$cell] = ['status' => $row];
      }
      elseif (is_array($row)) {
        $normalized[$cell] = $row;
      }
      elseif ($row === NULL) {
        continue;
      }
      else {
        throw new \InvalidArgumentException('district_prefetch_existing_invalid');
      }
    }
    return $normalized;
  }

  private function normalizeH3R10(string $cell, string $error): string {
    $cell = strtolower(trim($cell));
    if (!preg_match('/^[0-9a-f]{15}$/D', $cell)
      || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException($error);
    }
    return $cell;
  }

  private function assertPlan(array $plan): void {
    if (($plan['schema'] ?? NULL) !== self::PLAN_SCHEMA) {
      throw new \InvalidArgumentException('district_prefetch_plan_invalid');
    }
    $rings = $plan['rings'] ?? NULL;
    if (!is_int($rings) || $rings < self::MIN_RINGS || $rings > self::MAX_RINGS) {
      throw new \InvalidArgumentException('district_prefetch_plan_invalid');
    }
    if (!is_string($plan['origin_h3_r10'] ?? NULL) || !is_array($plan['entries'] ?? NULL) || !array_is_list($plan['entries'])) {
      throw new \InvalidArgumentException('district_prefetch_plan_invalid');
    }
    $this->normalizeH3R10($plan['origin_h3_r10'], 'district_prefetch_plan_invalid');
  }

  /**
   * @return array<string, mixed>
   */
  private function normalizeTemplate(array $base_request): array {
    $template = [];
    foreach (self::TEMPLATE_FIELDS as $field) {
      if (array_key_exists($field, $base_request) && $base_request[$field] !== NULL) {
        $template[$field] = $base_request[$field];
      }
    }
    $campaign_id = $template['campaign_id'] ?? NULL;
    $world_id = $template['world_id'] ?? NULL;
    $level_id = $template['level_id'] ?? NULL;
    $has_profile = array_key_exists('profile_id', $template) || array_key_exists('profile', $template);
    $has_source = array_key_exists('source_kind', $template);
    if (!is_int($campaign_id) || $campaign_id <= 0
      || !is_string($world_id) || $world_id === '' || trim($world_id) !== $world_id
      || !is_int($level_id)
      || !$has_profile || !$has_source) {
      throw new \InvalidArgumentException('district_prefetch_request_invalid');
    }
    return $template;
  }

  /**
   * Reconstructs the exact immutable request stored for an existing row.
   *
   * @return array<string, mixed>
   */
  private function requestFromRow(array $row, string $urgency): array {
    $verified = $this->validatedRowRequest($row);
    $verified['urgency'] = $urgency;
    return $verified;
  }

  /**
   * Decodes, validates, and hash-verifies the immutable stored request.
   *
   * @return array<string, mixed>
   */
  private function validatedRowRequest(array $row): array {
    $raw = $row['request_json'] ?? NULL;
    if (!is_string($raw) || $raw === '') {
      throw new \UnexpectedValueException('district_job_request_invalid');
    }
    try {
      $request = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('district_job_request_invalid', 0, $exception);
    }
    if (!is_array($request) || array_is_list($request)) {
      throw new \UnexpectedValueException('district_job_request_invalid');
    }
    $stored_hash = $row['request_hash'] ?? NULL;
    if (!is_string($stored_hash) || $stored_hash === ''
      || !hash_equals($stored_hash, $this->districtJobs->requestHash($request))) {
      throw new \UnexpectedValueException('district_job_request_invalid');
    }
    return $request;
  }

  /**
   * Builds a new-cell template from a ready source row without changing its hash.
   *
   * Derived seeds are omitted so each destination cell gets its own derived
   * seed; explicit source seeds are preserved.
   *
   * @return array<string, mixed>
   */
  private function sourceTemplate(array $row): array {
    $template = [
      'campaign_id' => (int) $row['campaign_id'],
      'world_id' => (string) $row['world_id'],
      'level_id' => (int) $row['level_id'],
      'profile_id' => (string) $row['profile_id'],
      'source_kind' => (string) $row['source_kind'],
    ];
    $stored = $this->validatedRowRequest($row);
    $material = json_encode([
      (int) $row['campaign_id'],
      (string) $row['world_id'],
      (int) $row['level_id'],
      (string) $row['h3_r10'],
      (string) $row['profile_id'],
      (string) $row['source_kind'],
    ], JSON_THROW_ON_ERROR);
    $derived = (int) (hexdec(substr(hash('sha256', $material), 0, 8)) & 0x7FFFFFFF);
    if ((int) $row['seed'] !== $derived) {
      $template['seed'] = (int) $row['seed'];
    }
    if (array_key_exists('source_version_id', $stored) && $stored['source_version_id'] !== NULL) {
      $template['source_version_id'] = $stored['source_version_id'];
    }
    if (array_key_exists('private_policy', $stored) && is_array($stored['private_policy'])) {
      $template['private_policy'] = $stored['private_policy'];
    }
    return $template;
  }

}
