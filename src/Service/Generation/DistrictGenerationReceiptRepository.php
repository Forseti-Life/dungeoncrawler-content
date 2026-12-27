<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Durable receipt repository keyed by an immutable generation request hash.
 *
 * Receipts conform to the district-generation-receipt-v1 contract. Immutable
 * request fields (identity, source versions, seed domains, metadata) are
 * hashed and stored separately from mutable lifecycle state so resumes can
 * verify the original request before returning or updating a receipt.
 */
final class DistrictGenerationReceiptRepository {

  public const SCHEMA_VERSION = 'district-generation-receipt-v1';

  private const TABLE = 'dungeoncrawler_content_district_generation_receipts';

  private const STATE_KEYS = [
    'elevation_state',
    'child_artifacts',
    'validation',
    'readiness',
  ];

  private const IMMUTABLE_KEYS = [
    'receipt_id',
    'generated_at',
    'district_id',
    'campaign_id',
    'world_id',
    'level_id',
    'profile_id',
    'h3_r8',
    'h3_r10',
    'seed_domains',
    'source_versions',
    'metadata',
  ];

  private const REQUIRED_RECEIPT_KEYS = [
    'schema_version',
    'district_id',
    'world_id',
    'level_id',
    'profile_id',
    'h3_r8',
    'h3_r10',
    'seed_domains',
    'source_versions',
    'elevation_state',
    'child_artifacts',
    'validation',
    'readiness',
    'metadata',
  ];

  private const DEFAULT_ELEVATION_STATE = [
    'status' => 'pending',
  ];

  private const DEFAULT_VALIDATION = [
    'status' => 'pending',
    'valid' => FALSE,
    'errors' => [],
    'warnings' => [],
  ];

  private const DEFAULT_READINESS = [
    'status' => 'pending',
    'ready' => FALSE,
    'blockers' => [],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Return the immutable SHA-256 hash for a validated receipt request.
   */
  public function requestHash(array $request): string {
    return $this->normalizeRequest($request)['hash'];
  }

  /**
   * Create a new receipt, failing when one already exists for the identity.
   *
   * @return array<string, mixed>
   *   The stored receipt wrapper.
   */
  public function create(array $request): array {
    $material = $this->normalizeRequest($request);
    $receipt_key = $this->identityKeyFromImmutable($material['immutable']);
    $name = $this->lockName($receipt_key);
    $this->acquireLock($name);
    try {
      $existing = $this->loadRowByKey($receipt_key);
      if ($existing !== NULL) {
        $this->assertRequestMatches($existing, $material['hash'], $material['json']);
        throw new \RuntimeException('district_generation_receipt_exists');
      }
      return $this->insertReceipt($receipt_key, $material);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Create the receipt for a request or resume its existing immutable match.
   *
   * @return array<string, mixed>
   *   The stored receipt wrapper.
   */
  public function createOrResume(array $request): array {
    $material = $this->normalizeRequest($request);
    $receipt_key = $this->identityKeyFromImmutable($material['immutable']);
    $name = $this->lockName($receipt_key);
    $this->acquireLock($name);
    try {
      $existing = $this->loadRowByKey($receipt_key);
      if ($existing !== NULL) {
        $this->assertRequestMatches($existing, $material['hash'], $material['json']);
        return $this->wrapRow($existing, FALSE);
      }
      return $this->insertReceipt($receipt_key, $material);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Resume an existing receipt after verifying its immutable request hash.
   *
   * @return array<string, mixed>
   *   The stored receipt wrapper.
   */
  public function resume(array $request): array {
    $material = $this->normalizeRequest($request);
    $receipt_key = $this->identityKeyFromImmutable($material['immutable']);
    $name = $this->lockName($receipt_key);
    $this->acquireLock($name);
    try {
      $existing = $this->loadRowByKey($receipt_key);
      if ($existing === NULL) {
        throw new \RuntimeException('district_generation_receipt_not_found');
      }
      $this->assertRequestMatches($existing, $material['hash'], $material['json']);
      return $this->wrapRow($existing, FALSE);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Load a stored receipt by district identity, or NULL when absent.
   *
   * @return array<string, mixed>|null
   *   The stored receipt wrapper, or NULL.
   */
  public function load(?string $campaign_id, string $world_id, int $level_id, string $h3_r10): ?array {
    if ($campaign_id !== NULL && mb_strlen($campaign_id) < 1) {
      $this->invalid('district_generation_receipt_lookup_invalid', 'campaign_id');
    }
    $this->assertNonWhitespaceString($world_id, 'district_generation_receipt_lookup_invalid', 'world_id');
    $this->assertH3($h3_r10, '8a', 'district_generation_receipt_lookup_invalid', 'h3_r10');
    $row = $this->loadRowByKey($this->identityKey($campaign_id, $world_id, $level_id, $h3_r10));
    return $row === NULL ? NULL : $this->wrapRow($row, FALSE);
  }

  /**
   * Apply mutable lifecycle state to an existing receipt.
   *
   * Accepted state keys are elevation_state, child_artifacts, validation, and
   * readiness. The request hash must match the stored immutable request.
   *
   * @return array<string, mixed>
   *   The updated receipt wrapper.
   */
  public function updateState(array $request, array $state): array {
    if ($state === [] || array_is_list($state)) {
      $this->invalid('district_generation_receipt_state_invalid', 'state must be a non-empty object');
    }
    foreach (array_keys($state) as $key) {
      if (!in_array($key, self::STATE_KEYS, TRUE)) {
        $this->invalid('district_generation_receipt_state_invalid', 'unexpected state property ' . (string) $key);
      }
    }
    return $this->mutate($request, function (array $receipt) use ($state): array {
      foreach ($state as $key => $value) {
        $receipt[$key] = $value;
      }
      return $receipt;
    });
  }

  /**
   * Register or update a child artifact on an existing receipt.
   *
   * @return array<string, mixed>
   *   The updated receipt wrapper.
   */
  public function recordChildArtifact(array $request, array $artifact): array {
    if ($artifact === [] || array_is_list($artifact)) {
      $this->invalid('district_generation_receipt_artifact_invalid', 'artifact must be an object');
    }
    if (!isset($artifact['artifact_id']) || !is_string($artifact['artifact_id']) || $artifact['artifact_id'] === '') {
      $this->invalid('district_generation_receipt_artifact_invalid', 'artifact_id');
    }
    return $this->mutate($request, function (array $receipt) use ($artifact): array {
      $artifact_id = $artifact['artifact_id'];
      $updated = FALSE;
      foreach ($receipt['child_artifacts'] as $index => $existing) {
        if (!is_array($existing) || ($existing['artifact_id'] ?? NULL) !== $artifact_id) {
          continue;
        }
        if (($existing['artifact_type'] ?? NULL) !== ($artifact['artifact_type'] ?? NULL)
          || ($existing['artifact_version'] ?? NULL) !== ($artifact['artifact_version'] ?? NULL)) {
          throw new \RuntimeException('district_generation_receipt_artifact_conflict');
        }
        $receipt['child_artifacts'][$index] = $artifact;
        $updated = TRUE;
        break;
      }
      if (!$updated) {
        $receipt['child_artifacts'][] = $artifact;
      }
      return $receipt;
    });
  }

  /**
   * Normalize and validate a request into immutable material and initial state.
   *
   * @return array{immutable: array<string, mixed>, json: string, hash: string, receipt: array<string, mixed>}
   *   Canonical immutable request, its JSON encoding, SHA-256 hash, and the
   *   initial canonical receipt document.
   */
  private function normalizeRequest(array $request): array {
    $code = 'district_generation_receipt_request_invalid';
    if ($request === [] || array_is_list($request)) {
      $this->invalid($code, 'request must be an object');
    }
    $allowed = array_merge(['schema_version'], self::IMMUTABLE_KEYS, self::STATE_KEYS);
    foreach (array_keys($request) as $key) {
      if (!in_array($key, $allowed, TRUE)) {
        $this->invalid($code, 'unexpected request property ' . (string) $key);
      }
    }
    if (array_key_exists('schema_version', $request) && $request['schema_version'] !== self::SCHEMA_VERSION) {
      $this->invalid($code, 'schema_version');
    }

    $immutable = ['schema_version' => self::SCHEMA_VERSION];
    foreach (self::IMMUTABLE_KEYS as $key) {
      if (array_key_exists($key, $request)) {
        $immutable[$key] = $request[$key];
      }
    }

    $receipt = $immutable;
    foreach (self::STATE_KEYS as $key) {
      if (array_key_exists($key, $request)) {
        $receipt[$key] = $request[$key];
      }
      else {
        $receipt[$key] = match ($key) {
          'elevation_state' => self::DEFAULT_ELEVATION_STATE,
          'child_artifacts' => [],
          'validation' => self::DEFAULT_VALIDATION,
          'readiness' => self::DEFAULT_READINESS,
        };
      }
    }
    $this->assertValidReceipt($receipt, $code);

    $canonical_immutable = $this->canonicalize($immutable, $code);
    if (!is_array($canonical_immutable)) {
      $this->invalid($code, 'immutable request');
    }
    $json = $this->encode($canonical_immutable, $code);
    $canonical_receipt = $this->canonicalize($receipt, $code);
    if (!is_array($canonical_receipt)) {
      $this->invalid($code, 'receipt');
    }
    return [
      'immutable' => $canonical_immutable,
      'json' => $json,
      'hash' => hash('sha256', $json),
      'receipt' => $canonical_receipt,
    ];
  }

  /**
   * Insert a new receipt row from normalized request material.
   *
   * @param array{immutable: array<string, mixed>, json: string, hash: string, receipt: array<string, mixed>} $material
   *   Normalized request material.
   *
   * @return array<string, mixed>
   *   The stored receipt wrapper.
   */
  private function insertReceipt(string $receipt_key, array $material): array {
    $receipt = $material['receipt'];
    $immutable = $material['immutable'];
    $receipt_json = $this->encode($receipt, 'district_generation_receipt_invalid');
    $now = time();
    $this->database->insert(self::TABLE)->fields([
      'receipt_key' => $receipt_key,
      'campaign_id' => $immutable['campaign_id'] ?? NULL,
      'world_id' => $immutable['world_id'],
      'level_id' => $immutable['level_id'],
      'district_id' => $immutable['district_id'],
      'profile_id' => $immutable['profile_id'],
      'h3_r8' => $immutable['h3_r8'],
      'h3_r10' => $immutable['h3_r10'],
      'request_hash' => $material['hash'],
      'request_json' => $material['json'],
      'receipt_hash' => hash('sha256', $receipt_json),
      'receipt_json' => $receipt_json,
      'readiness_status' => $receipt['readiness']['status'],
      'created' => $now,
      'updated' => $now,
    ])->execute();
    $row = $this->loadRowByKey($receipt_key);
    if ($row === NULL) {
      throw new \UnexpectedValueException('district_generation_receipt_integrity_invalid:insert');
    }
    return $this->wrapRow($row, TRUE);
  }

  /**
   * Apply a locked state mutation to a stored receipt.
   *
   * @param callable(array<string, mixed>): array<string, mixed> $mutator
   *   Receives the decoded receipt and returns the modified receipt.
   *
   * @return array<string, mixed>
   *   The updated receipt wrapper.
   */
  private function mutate(array $request, callable $mutator): array {
    $material = $this->normalizeRequest($request);
    $receipt_key = $this->identityKeyFromImmutable($material['immutable']);
    $name = $this->lockName($receipt_key);
    $this->acquireLock($name);
    try {
      $row = $this->loadRowByKey($receipt_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_generation_receipt_not_found');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      $receipt = $this->decodeRow($row);
      if (($receipt['readiness']['ready'] ?? FALSE) === TRUE) {
        throw new \RuntimeException('district_generation_receipt_ready_terminal');
      }

      $updated_receipt = $mutator($receipt);
      $code = 'district_generation_receipt_state_invalid';
      $this->assertValidReceipt($updated_receipt, $code);
      $canonical = $this->canonicalize($updated_receipt, $code);
      if (!is_array($canonical)) {
        $this->invalid($code, 'receipt');
      }
      $immutable = $this->canonicalize($this->extractImmutable($canonical), $code);
      $immutable_json = $this->encode($immutable, $code);
      if (!hash_equals((string) $row['request_json'], $immutable_json)) {
        throw new \RuntimeException('district_generation_receipt_immutable_mutation');
      }

      $receipt_json = $this->encode($canonical, $code);
      $receipt_hash = hash('sha256', $receipt_json);
      $changed = (int) $this->database->update(self::TABLE)
        ->fields([
          'receipt_hash' => $receipt_hash,
          'receipt_json' => $receipt_json,
          'readiness_status' => $canonical['readiness']['status'],
          'updated' => max(time(), (int) $row['updated']),
        ])
        ->condition('receipt_key', $receipt_key)
        ->condition('request_hash', $material['hash'])
        ->condition('receipt_hash', (string) $row['receipt_hash'])
        ->execute();
      if ($changed !== 1) {
        throw new \RuntimeException('district_generation_receipt_update_conflict');
      }
      $updated_row = $this->loadRowByKey($receipt_key);
      if ($updated_row === NULL) {
        throw new \UnexpectedValueException('district_generation_receipt_integrity_invalid:missing_after_update');
      }
      return $this->wrapRow($updated_row, FALSE);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Extract the canonical immutable portion of a receipt document.
   *
   * @return array<string, mixed>
   *   Immutable request fields.
   */
  private function extractImmutable(array $receipt): array {
    $immutable = ['schema_version' => $receipt['schema_version']];
    foreach (self::IMMUTABLE_KEYS as $key) {
      if (array_key_exists($key, $receipt)) {
        $immutable[$key] = $receipt[$key];
      }
    }
    return $immutable;
  }

  /**
   * Load one receipt row by its primary key.
   *
   * @return array<string, mixed>|null
   *   The database row, or NULL.
   */
  private function loadRowByKey(string $receipt_key): ?array {
    $row = $this->database->select(self::TABLE, 'r')
      ->fields('r')
      ->condition('receipt_key', $receipt_key)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Verify stored request and receipt integrity and decode the receipt.
   *
   * @return array<string, mixed>
   *   The verified receipt document.
   */
  private function decodeRow(array $row): array {
    $code = 'district_generation_receipt_integrity_invalid';
    foreach (['receipt_key', 'request_hash', 'request_json', 'receipt_hash', 'receipt_json', 'world_id', 'level_id', 'district_id', 'profile_id', 'h3_r8', 'h3_r10'] as $column) {
      if (!array_key_exists($column, $row)) {
        throw new \UnexpectedValueException($code . ':missing_column:' . $column);
      }
    }
    if (!is_string($row['request_hash']) || !is_string($row['request_json'])
      || !is_string($row['receipt_hash']) || !is_string($row['receipt_json'])) {
      throw new \UnexpectedValueException($code . ':non_string_payload');
    }
    if (!hash_equals($row['request_hash'], hash('sha256', $row['request_json']))) {
      throw new \UnexpectedValueException($code . ':request_hash');
    }
    if (!hash_equals($row['receipt_hash'], hash('sha256', $row['receipt_json']))) {
      throw new \UnexpectedValueException($code . ':receipt_hash');
    }
    try {
      $request = json_decode($row['request_json'], TRUE, 512, JSON_THROW_ON_ERROR);
      $receipt = json_decode($row['receipt_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException($code . ':json', 0, $exception);
    }
    if (!is_array($request) || !is_array($receipt)) {
      throw new \UnexpectedValueException($code . ':payload_type');
    }
    if (($request['schema_version'] ?? NULL) !== self::SCHEMA_VERSION) {
      throw new \UnexpectedValueException($code . ':schema_version');
    }
    $this->assertValidReceipt($receipt, $code);

    $campaign_id = isset($row['campaign_id']) ? (string) $row['campaign_id'] : NULL;
    if (($request['campaign_id'] ?? NULL) !== $campaign_id) {
      throw new \UnexpectedValueException($code . ':campaign_id');
    }
    foreach (['world_id', 'level_id', 'district_id', 'profile_id', 'h3_r8', 'h3_r10'] as $field) {
      if ((string) $row[$field] !== (string) $request[$field]) {
        throw new \UnexpectedValueException($code . ':' . $field);
      }
    }
    if (!hash_equals((string) $row['receipt_key'], $this->identityKey($campaign_id, (string) $row['world_id'], (int) $row['level_id'], (string) $row['h3_r10']))) {
      throw new \UnexpectedValueException($code . ':receipt_key');
    }
    $immutable = $this->canonicalize($this->extractImmutable($receipt), $code);
    if (!is_array($immutable) || !hash_equals($row['request_json'], $this->encode($immutable, $code))) {
      throw new \UnexpectedValueException($code . ':immutable_mismatch');
    }
    return $receipt;
  }

  /**
   * Build the public receipt wrapper for a stored row.
   *
   * @return array<string, mixed>
   *   Receipt wrapper with verified receipt document and metadata.
   */
  private function wrapRow(array $row, bool $created): array {
    $receipt = $this->decodeRow($row);
    return [
      'receipt_key' => (string) $row['receipt_key'],
      'request_hash' => (string) $row['request_hash'],
      'receipt_hash' => (string) $row['receipt_hash'],
      'created' => $created,
      'created_at' => (int) ($row['created'] ?? 0),
      'updated_at' => (int) ($row['updated'] ?? 0),
      'receipt' => $receipt,
    ];
  }

  /**
   * Assert that a stored row matches the canonical immutable request.
   */
  private function assertRequestMatches(array $row, string $hash, string $json): void {
    if (!is_string($row['request_hash'] ?? NULL)
      || !is_string($row['request_json'] ?? NULL)
      || !hash_equals($row['request_hash'], $hash)
      || $row['request_json'] !== $json) {
      throw new \RuntimeException('district_generation_receipt_request_conflict');
    }
  }

  /**
   * Compute the immutable receipt hash key from canonical request material.
   */
  private function identityKeyFromImmutable(array $immutable): string {
    $campaign_id = array_key_exists('campaign_id', $immutable) ? (string) $immutable['campaign_id'] : NULL;
    return $this->identityKey($campaign_id, (string) $immutable['world_id'], (int) $immutable['level_id'], (string) $immutable['h3_r10']);
  }

  /**
   * Compute the canonical hash key for a district receipt identity.
   */
  private function identityKey(?string $campaign_id, string $world_id, int $level_id, string $h3_r10): string {
    return hash('sha256', json_encode([
      $campaign_id,
      $world_id,
      $level_id,
      $h3_r10,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

  private function lockName(string $receipt_key): string {
    return 'district_generation_receipt.' . $receipt_key;
  }

  private function acquireLock(string $name): void {
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('district_generation_receipt_busy');
    }
  }

  /**
   * Validate a receipt document against the v1 contract invariants.
   */
  private function assertValidReceipt(array $receipt, string $code): void {
    if ($receipt === [] || array_is_list($receipt)) {
      $this->invalid($code, 'receipt must be an object');
    }
    $allowed = array_merge(['schema_version'], self::IMMUTABLE_KEYS, self::STATE_KEYS);
    foreach (array_keys($receipt) as $key) {
      if (!in_array($key, $allowed, TRUE)) {
        $this->invalid($code, 'unexpected property ' . (string) $key);
      }
    }
    foreach (self::REQUIRED_RECEIPT_KEYS as $key) {
      if (!array_key_exists($key, $receipt)) {
        $this->invalid($code, 'missing required property ' . $key);
      }
    }
    if ($receipt['schema_version'] !== self::SCHEMA_VERSION) {
      $this->invalid($code, 'schema_version');
    }
    if (array_key_exists('receipt_id', $receipt)) {
      $this->assertString($receipt['receipt_id'], $code, 'receipt_id', 1, 128);
    }
    if (array_key_exists('generated_at', $receipt)) {
      $this->assertDateTime($receipt['generated_at'], $code, 'generated_at');
    }
    $this->assertNonWhitespaceString($receipt['district_id'], $code, 'district_id');
    $this->assertNonWhitespaceString($receipt['world_id'], $code, 'world_id');
    $this->assertNonWhitespaceString($receipt['profile_id'], $code, 'profile_id');
    if (array_key_exists('campaign_id', $receipt)) {
      $this->assertString($receipt['campaign_id'], $code, 'campaign_id', 1);
    }
    $this->assertInt($receipt['level_id'], $code, 'level_id');
    $this->assertH3($receipt['h3_r8'], '88', $code, 'h3_r8');
    $this->assertH3($receipt['h3_r10'], '8a', $code, 'h3_r10');
    $this->assertStringMap($receipt['seed_domains'], $code, 'seed_domains');
    $this->assertStringMap($receipt['source_versions'], $code, 'source_versions');
    $this->assertElevationState($receipt['elevation_state'], $code);
    $this->assertChildArtifacts($receipt['child_artifacts'], $code);
    $this->assertValidation($receipt['validation'], $code);
    $this->assertReadiness($receipt['readiness'], $code);
    $this->assertMetadata($receipt['metadata'], $code);
  }

  private function assertElevationState(mixed $state, string $code): void {
    $path = 'elevation_state';
    if (!$this->isObject($state)) {
      $this->invalid($code, $path);
    }
    $allowed = ['status', 'source_dataset', 'source_version', 'resolution_meters', 'vertical_datum', 'baseline_meters', 'prefilled_cells', 'total_cells', 'confidence', 'updated_at', 'errors'];
    foreach (array_keys($state) as $key) {
      if (!in_array($key, $allowed, TRUE)) {
        $this->invalid($code, $path . '.' . (string) $key);
      }
    }
    if (!array_key_exists('status', $state) || !in_array($state['status'], ['pending', 'partial', 'ready', 'failed'], TRUE)) {
      $this->invalid($code, $path . '.status');
    }
    foreach (['source_dataset', 'source_version'] as $key) {
      if (array_key_exists($key, $state)) {
        $this->assertString($state[$key], $code, $path . '.' . $key);
      }
    }
    if (array_key_exists('resolution_meters', $state)) {
      $this->assertNumber($state['resolution_meters'], $code, $path . '.resolution_meters', 0.0);
    }
    if (array_key_exists('vertical_datum', $state) && $state['vertical_datum'] !== NULL) {
      $this->assertString($state['vertical_datum'], $code, $path . '.vertical_datum');
    }
    if (array_key_exists('baseline_meters', $state) && $state['baseline_meters'] !== NULL) {
      $this->assertNumber($state['baseline_meters'], $code, $path . '.baseline_meters');
    }
    foreach (['prefilled_cells', 'total_cells'] as $key) {
      if (array_key_exists($key, $state)) {
        $this->assertInt($state[$key], $code, $path . '.' . $key, 0);
      }
    }
    if (array_key_exists('confidence', $state)) {
      $this->assertNumber($state['confidence'], $code, $path . '.confidence', 0.0, 1.0);
    }
    if (array_key_exists('updated_at', $state)) {
      $this->assertDateTime($state['updated_at'], $code, $path . '.updated_at');
    }
    if (array_key_exists('errors', $state)) {
      $this->assertStringList($state['errors'], $code, $path . '.errors', 1);
    }
  }

  private function assertChildArtifacts(mixed $artifacts, string $code): void {
    if (!is_array($artifacts) || !array_is_list($artifacts)) {
      $this->invalid($code, 'child_artifacts');
    }
    $required = ['artifact_id', 'artifact_type', 'artifact_version', 'status'];
    $allowed = array_merge($required, ['uri', 'checksum']);
    foreach ($artifacts as $index => $artifact) {
      $path = 'child_artifacts[' . $index . ']';
      if (!$this->isObject($artifact)) {
        $this->invalid($code, $path);
      }
      foreach (array_keys($artifact) as $key) {
        if (!in_array($key, $allowed, TRUE)) {
          $this->invalid($code, $path . '.' . (string) $key);
        }
      }
      foreach ($required as $key) {
        if (!array_key_exists($key, $artifact)) {
          $this->invalid($code, $path . '.' . $key . ' missing');
        }
      }
      foreach (['artifact_id', 'artifact_type', 'artifact_version'] as $key) {
        $this->assertString($artifact[$key], $code, $path . '.' . $key, 1);
      }
      if (!in_array($artifact['status'], ['pending', 'ready', 'failed'], TRUE)) {
        $this->invalid($code, $path . '.status');
      }
      if (array_key_exists('uri', $artifact)) {
        $this->assertString($artifact['uri'], $code, $path . '.uri', 1);
      }
      if (array_key_exists('checksum', $artifact)) {
        $this->assertPattern($artifact['checksum'], '/^[a-f0-9]{64}$/D', $code, $path . '.checksum');
      }
    }
  }

  private function assertValidation(mixed $validation, string $code): void {
    $path = 'validation';
    if (!$this->isObject($validation)) {
      $this->invalid($code, $path);
    }
    $allowed = ['status', 'valid', 'errors', 'warnings', 'validator_version', 'checked_at'];
    foreach (array_keys($validation) as $key) {
      if (!in_array($key, $allowed, TRUE)) {
        $this->invalid($code, $path . '.' . (string) $key);
      }
    }
    foreach (['status', 'valid', 'errors', 'warnings'] as $key) {
      if (!array_key_exists($key, $validation)) {
        $this->invalid($code, $path . '.' . $key . ' missing');
      }
    }
    if (!in_array($validation['status'], ['pending', 'passed', 'failed'], TRUE)) {
      $this->invalid($code, $path . '.status');
    }
    if (!is_bool($validation['valid'])) {
      $this->invalid($code, $path . '.valid');
    }
    $this->assertStringList($validation['errors'], $code, $path . '.errors', 1);
    $this->assertStringList($validation['warnings'], $code, $path . '.warnings', 1);
    if (array_key_exists('validator_version', $validation)) {
      $this->assertString($validation['validator_version'], $code, $path . '.validator_version', 1);
    }
    if (array_key_exists('checked_at', $validation)) {
      $this->assertDateTime($validation['checked_at'], $code, $path . '.checked_at');
    }
  }

  private function assertReadiness(mixed $readiness, string $code): void {
    $path = 'readiness';
    if (!$this->isObject($readiness)) {
      $this->invalid($code, $path);
    }
    $allowed = ['status', 'ready', 'blockers', 'next_action', 'completed_at'];
    foreach (array_keys($readiness) as $key) {
      if (!in_array($key, $allowed, TRUE)) {
        $this->invalid($code, $path . '.' . (string) $key);
      }
    }
    foreach (['status', 'ready', 'blockers'] as $key) {
      if (!array_key_exists($key, $readiness)) {
        $this->invalid($code, $path . '.' . $key . ' missing');
      }
    }
    if (!in_array($readiness['status'], ['pending', 'blocked', 'ready', 'failed'], TRUE)) {
      $this->invalid($code, $path . '.status');
    }
    if (!is_bool($readiness['ready'])) {
      $this->invalid($code, $path . '.ready');
    }
    $this->assertStringList($readiness['blockers'], $code, $path . '.blockers', 1);
    if ($readiness['ready'] === TRUE && $readiness['blockers'] !== []) {
      $this->invalid($code, $path . '.blockers must be empty when ready');
    }
    if (array_key_exists('next_action', $readiness)) {
      $this->assertString($readiness['next_action'], $code, $path . '.next_action', 1);
    }
    if (array_key_exists('completed_at', $readiness)) {
      $this->assertDateTime($readiness['completed_at'], $code, $path . '.completed_at');
    }
  }

  private function assertMetadata(mixed $metadata, string $code): void {
    $path = 'metadata';
    if (!$this->isObject($metadata)) {
      $this->invalid($code, $path);
    }
    foreach (['tags', 'provenance', 'catalog_version'] as $key) {
      if (!array_key_exists($key, $metadata)) {
        $this->invalid($code, $path . '.' . $key . ' missing');
      }
    }
    if (!is_array($metadata['tags']) || !array_is_list($metadata['tags'])) {
      $this->invalid($code, $path . '.tags');
    }
    if (count($metadata['tags']) > 50) {
      $this->invalid($code, $path . '.tags maxItems');
    }
    $seen = [];
    foreach ($metadata['tags'] as $tag) {
      if (!is_string($tag)) {
        $this->invalid($code, $path . '.tags item');
      }
      $key = serialize($tag);
      if (isset($seen[$key])) {
        $this->invalid($code, $path . '.tags duplicate');
      }
      $seen[$key] = TRUE;
    }
    if (!$this->isObject($metadata['provenance'])) {
      $this->invalid($code, $path . '.provenance');
    }
    $this->assertPattern($metadata['catalog_version'], '/^[a-f0-9]{64}$/D', $code, $path . '.catalog_version');
    if (array_key_exists('map_context_id', $metadata)) {
      $this->assertString($metadata['map_context_id'], $code, $path . '.map_context_id');
    }
    if (array_key_exists('world_id', $metadata)) {
      $this->assertNonWhitespaceString($metadata['world_id'], $code, $path . '.world_id');
    }
    if (array_key_exists('level_id', $metadata)) {
      $this->assertInt($metadata['level_id'], $code, $path . '.level_id');
    }
    if (array_key_exists('ceiling_height_ft', $metadata)) {
      $this->assertInt($metadata['ceiling_height_ft'], $code, $path . '.ceiling_height_ft', 1);
    }
    if (array_key_exists('h3_origin', $metadata)) {
      $origin = $metadata['h3_origin'];
      if (!$this->isObject($origin)) {
        $this->invalid($code, $path . '.h3_origin');
      }
      foreach (array_keys($origin) as $key) {
        if (!in_array($key, ['latitude', 'longitude'], TRUE)) {
          $this->invalid($code, $path . '.h3_origin.' . (string) $key);
        }
      }
      foreach (['latitude', 'longitude'] as $key) {
        if (!array_key_exists($key, $origin)) {
          $this->invalid($code, $path . '.h3_origin.' . $key . ' missing');
        }
      }
      $this->assertNumber($origin['latitude'], $code, $path . '.h3_origin.latitude', -90.0, 90.0);
      $this->assertNumber($origin['longitude'], $code, $path . '.h3_origin.longitude', -180.0, 180.0);
    }
  }

  private function assertStringMap(mixed $value, string $code, string $path): void {
    if (!$this->isObject($value) || $value === []) {
      $this->invalid($code, $path);
    }
    foreach ($value as $key => $item) {
      if (!is_string($item)) {
        $this->invalid($code, $path . '.' . (string) $key);
      }
      $length = mb_strlen($item);
      if ($length < 1 || $length > 512) {
        $this->invalid($code, $path . '.' . (string) $key);
      }
    }
  }

  private function assertStringList(mixed $value, string $code, string $path, int $min_length = 0): void {
    if (!is_array($value) || !array_is_list($value)) {
      $this->invalid($code, $path);
    }
    foreach ($value as $item) {
      if (!is_string($item) || mb_strlen($item) < $min_length) {
        $this->invalid($code, $path . ' item');
      }
    }
  }

  private function assertString(mixed $value, string $code, string $path, int $min_length = 0, ?int $max_length = NULL): void {
    if (!is_string($value)) {
      $this->invalid($code, $path);
    }
    $length = mb_strlen($value);
    if ($length < $min_length || ($max_length !== NULL && $length > $max_length)) {
      $this->invalid($code, $path);
    }
  }

  private function assertNonWhitespaceString(mixed $value, string $code, string $path): void {
    if (!is_string($value) || preg_match('/^\S(?:.*\S)?$/D', $value) !== 1) {
      $this->invalid($code, $path);
    }
  }

  private function assertPattern(mixed $value, string $pattern, string $code, string $path): void {
    if (!is_string($value) || preg_match($pattern, $value) !== 1) {
      $this->invalid($code, $path);
    }
  }

  private function assertH3(mixed $value, string $prefix, string $code, string $path): void {
    $this->assertPattern($value, '/^' . $prefix . '[0-9a-f]{13}$/D', $code, $path);
  }

  private function assertInt(mixed $value, string $code, string $path, ?int $minimum = NULL): void {
    if (!is_int($value) || ($minimum !== NULL && $value < $minimum)) {
      $this->invalid($code, $path);
    }
  }

  private function assertNumber(mixed $value, string $code, string $path, ?float $minimum = NULL, ?float $maximum = NULL): void {
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
      $this->invalid($code, $path);
    }
    if ($minimum !== NULL && $value < $minimum) {
      $this->invalid($code, $path);
    }
    if ($maximum !== NULL && $value > $maximum) {
      $this->invalid($code, $path);
    }
  }

  private function assertDateTime(mixed $value, string $code, string $path): void {
    if (!is_string($value)
      || preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $value, $matches) !== 1
      || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
      || (int) $matches[4] > 23 || (int) $matches[5] > 59 || (int) $matches[6] > 60) {
      $this->invalid($code, $path);
    }
    $zone = $matches[7];
    if ($zone !== 'Z' && ((int) substr($zone, 1, 2) > 23 || (int) substr($zone, 4, 2) > 59)) {
      $this->invalid($code, $path);
    }
  }

  private function isObject(mixed $value): bool {
    return is_array($value) && ($value === [] || !array_is_list($value));
  }

  /**
   * Recursively sort object keys while preserving list order.
   */
  private function canonicalize(mixed $value, string $code): mixed {
    if (is_object($value) || is_resource($value)) {
      $this->invalid($code, 'non-json value');
    }
    if (!is_array($value)) {
      if (is_float($value) && !is_finite($value)) {
        $this->invalid($code, 'non-finite number');
      }
      return $value;
    }
    if (array_is_list($value)) {
      return array_map(fn ($item) => $this->canonicalize($item, $code), $value);
    }
    ksort($value, SORT_STRING);
    foreach ($value as $key => $item) {
      $value[$key] = $this->canonicalize($item, $code);
    }
    return $value;
  }

  private function encode(mixed $value, string $code): string {
    try {
      return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \InvalidArgumentException($code . ':json', 0, $exception);
    }
  }

  private function invalid(string $code, string $detail): never {
    throw new \InvalidArgumentException($code . ':' . $detail);
  }

}
