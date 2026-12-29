<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\UserSession;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalActorPortraitService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * DG-029 persistence adapter from DG-028 placement plans to campaign actors.
 *
 * Consumes a DG-028 ActorPlacementPlanner receipt and the DG-027 resolution
 * receipts that produced its candidates. It validates the plan, source
 * receipt binding, canonical actor definition selection and version, campaign
 * map world/level scope, and district R14 room-hex ownership before writing.
 * Every campaign actor is created exclusively through
 * ActorCommandProcessor::createPrepared('actor.campaign.instantiate', ...)
 * with placement binding disabled, mirroring ForestCavePopulationService.
 *
 * All writes run in one outer database transaction. Any failure rolls the
 * transaction back and rethrows, so a multi-placement plan never leaves a
 * partial actor set behind. Existing campaign actors for a deterministic
 * placement instance are reused only when their source actor, cell, world,
 * level, and campaign match exactly; conflicting state fails explicitly.
 *
 * Request contract:
 * - placement_plan (or plan): DG-028 actor-placement-plan-v1 receipt.
 * - candidate_receipts (or source_receipts/source_receipt/receipt): one
 *   DG-027 actor-candidate-resolution-v1 canonical receipt or a list of them.
 * - campaign_id: positive integer campaign ID.
 * - world_id: nonblank campaign world ID.
 * - level_id: integer campaign level ID.
 * - runtime_district_id is the second method argument and must be a nonblank
 *   trimmed string; if repeated in the request it must match exactly.
 *
 * Output:
 * - schema_version actor-instantiation-receipt-v1, basis
 *   actor_instantiation_service_v1, status instantiated, campaign/world/level
 *   scope, runtime district, plan/source hashes, actor counts, per-placement
 *   instance and actor receipts, and evidence flags. Evidence reports
 *   model_prompt_used false and mutation/placement/actor instantiation true
 *   only when at least one actor was created in this invocation.
 */
final class ActorInstantiationService {

  public const SCHEMA_VERSION = 'actor-instantiation-receipt-v1';
  public const BASIS = 'actor_instantiation_service_v1';
  public const STATUS_INSTANTIATED = 'instantiated';

  private const H3_RESOLUTION = 14;
  private const CELL_ROLE = 'room_hex';
  private const INSTANCE_PREFIX = 'da-';

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalDefinitionService $definitions,
    private readonly ActorCommandProcessor $actors,
    private readonly ?CanonicalActorPortraitService $portraits = NULL,
  ) {}

  /**
   * Materialize a DG-028 placement plan as campaign actors.
   *
   * @param array<string, mixed> $request
   *   Placement plan, source receipts, and campaign world/level scope.
   * @param string $runtime_district_id
   *   Runtime dungeon/district ID owning the placement cells.
   *
   * @return array<string, mixed>
   *   Actor instantiation receipt.
   */
  public function instantiate(array $request, string $runtime_district_id): array {
    if ($runtime_district_id === '' || trim($runtime_district_id) !== $runtime_district_id) {
      throw new \InvalidArgumentException('actor_instantiation_request_invalid');
    }
    $campaign_id = $request['campaign_id'] ?? NULL;
    $world_id = $request['world_id'] ?? NULL;
    $level_id = $request['level_id'] ?? NULL;
    if (!is_int($campaign_id) || $campaign_id <= 0
      || !is_string($world_id) || $world_id === '' || trim($world_id) !== $world_id
      || !is_int($level_id)) {
      throw new \InvalidArgumentException('actor_instantiation_request_invalid');
    }
    if (array_key_exists('runtime_district_id', $request)
      && $request['runtime_district_id'] !== $runtime_district_id) {
      throw new \InvalidArgumentException('actor_instantiation_request_invalid');
    }

    $plan = $request['placement_plan'] ?? $request['plan'] ?? NULL;
    if (!is_array($plan)) {
      throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
    }
    $plan_profile_id = $this->assertPlan($plan);
    $placements = $plan['placements'];

    $source = $this->collectSourceReceipts($request);
    $this->assertSourceBinding($placements, $source['candidates'], $plan_profile_id, $source['profiles']);

    $definition_states = [];
    $validated = [];
    foreach ($placements as $placement) {
      $key = $placement['actor_id'] . ':' . $placement['version'];
      if (!isset($definition_states[$key])) {
        $definition_states[$key] = $this->validateDefinition($placement);
      }
      $state = $definition_states[$key];
      if ($state['level'] !== $placement['level']) {
        throw new \UnexpectedValueException('actor_instantiation_definition_level_mismatch:' . $key);
      }
      $validated[] = [
        'placement' => $placement,
        'key' => $key,
        'state' => $state,
        'instance_id' => self::INSTANCE_PREFIX . substr(
          hash('sha256', $runtime_district_id . ':' . $placement['instance_key']),
          0,
          60
        ),
      ];
    }

    $this->assertMap($campaign_id, $runtime_district_id, $world_id, $level_id);
    $owner_id = $this->campaignOwner($campaign_id);
    $existing = $this->existingActors($campaign_id, $world_id, $level_id);
    $this->assertCellsAvailable($validated, $existing);

    foreach ($validated as $item) {
      $mapped = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
        ->condition('dungeon_id', $runtime_district_id)
        ->condition('room_id', $runtime_district_id)
        ->condition('h3_resolution', self::H3_RESOLUTION)
        ->condition('cell_role', self::CELL_ROLE)
        ->condition('h3_index', $item['placement']['h3_index'])
        ->countQuery()->execute()->fetchField();
      if ((int) $mapped !== 1) {
        throw new \RuntimeException('actor_instantiation_placement_unmapped:' . $item['placement']['h3_index']);
      }
    }

    $principal = new UserSession(['uid' => $owner_id]);
    $now = time();
    $created = 0;
    $reused = 0;
    $output_placements = [];
    $transaction = $this->database->startTransaction();
    try {
      foreach ($validated as $item) {
        $placement = $item['placement'];
        $instance_id = $item['instance_id'];
        if (isset($existing[$instance_id])) {
          $reused++;
          $output_placements[] = $placement + [
            'instance_id' => $instance_id,
            'actor_row_id' => (int) $existing[$instance_id]['id'],
            'actor_uuid' => self::nullableString($existing[$instance_id]['uuid'] ?? NULL),
            'source_canonical_actor_id' => $placement['actor_id'],
            'source_canonical_actor_version' => $placement['version'],
            'reused' => TRUE,
          ];
          continue;
        }

        $state = $item['state'];
        $state['content_id'] = $placement['actor_id'];
        $state['source_canonical_actor_id'] = $placement['actor_id'];
        $state['source_canonical_actor_version'] = $placement['version'];
        $state['_spawn'] = [
          'room_id' => $runtime_district_id,
          'placement_instance_id' => $instance_id,
        ];
        $character = array_replace($state, [
          'name' => $placement['name'],
          'type' => 'npc',
          'step' => 8,
        ]);
        $receipt = $this->actors->createPrepared('actor.campaign.instantiate', [
          'instance_id' => $instance_id,
          'campaign_id' => $campaign_id,
          'type' => 'npc',
          'role' => (string) ($state['role'] ?? 'npc'),
          'name' => $placement['name'],
          'level' => $state['level'],
          'ancestry' => (string) ($state['ancestry'] ?? ''),
          'class' => (string) ($state['class'] ?? ''),
          'hp_current' => $state['hp_current'],
          'hp_max' => $state['max_hp'],
          'armor_class' => $state['ac'],
          'experience_points' => (int) ($state['experience_points'] ?? 0),
          'portrait' => (string) ($state['portrait'] ?? ''),
          'position_h3' => $placement['h3_index'],
          'position_world_id' => $world_id,
          'position_level_id' => $level_id,
          'character_data' => self::encode($character),
          'state_data' => self::encode($state),
          'status' => 1,
          'lifecycle_state' => 'campaign_npc',
          'is_active' => 1,
          'joined' => $now,
          'updated' => $now,
        ], $principal);
        if (($receipt['committed'] ?? FALSE) !== TRUE
          || (int) ($receipt['actor_row_id'] ?? 0) <= 0) {
          throw new \RuntimeException('actor_instantiation_actor_not_committed:' . $instance_id);
        }
        $created++;
        $output_placements[] = $placement + [
          'instance_id' => $instance_id,
          'actor_row_id' => (int) $receipt['actor_row_id'],
          'actor_uuid' => self::nullableString($receipt['target']['actor_uuid'] ?? NULL),
          'source_canonical_actor_id' => $placement['actor_id'],
          'source_canonical_actor_version' => $placement['version'],
          'reused' => FALSE,
        ];
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'status' => self::STATUS_INSTANTIATED,
      'campaign_id' => $campaign_id,
      'runtime_district_id' => $runtime_district_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'actor_count' => count($output_placements),
      'created_count' => $created,
      'reused_count' => $reused,
      'plan_hash' => self::hash($plan),
      'source_receipt_count' => $source['receipt_count'],
      'source_hash' => self::hash($source['receipts']),
      'placements' => $output_placements,
      'evidence' => [
        'actor_authority' => ActorCommandProcessor::class,
        'definition_authority' => CanonicalDefinitionService::class,
        'placement_binding' => FALSE,
        'model_prompt_used' => FALSE,
        'mutation_performed' => $created > 0,
        'placement_performed' => $created > 0,
        'actor_instantiated' => $created > 0,
      ],
    ];
  }

  /**
   * Validate plan envelope, placements, and uniqueness.
   *
   * @return string|null
   *   Canonical/null plan profile ID.
   */
  private function assertPlan(array $plan): ?string {
    if (($plan['schema_version'] ?? NULL) !== ActorPlacementPlanner::SCHEMA_VERSION
      || ($plan['basis'] ?? NULL) !== ActorPlacementPlanner::BASIS
      || ($plan['status'] ?? NULL) !== ActorPlacementPlanner::STATUS_PLANNED) {
      throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
    }
    $evidence = $plan['evidence'] ?? NULL;
    if (!is_array($evidence)) {
      throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
    }
    foreach (['model_prompt_used', 'mutation_performed', 'placement_performed', 'actor_instantiated'] as $flag) {
      if (($evidence[$flag] ?? NULL) !== FALSE) {
        throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
      }
    }
    $profile_id = $plan['profile_id'] ?? NULL;
    if ($profile_id !== NULL && (!is_string($profile_id) || trim($profile_id) === '')) {
      throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
    }
    $placements = $plan['placements'] ?? NULL;
    if (!is_array($placements) || !array_is_list($placements) || $placements === []
      || !is_int($plan['actor_count'] ?? NULL) || $plan['actor_count'] !== count($placements)) {
      throw new \InvalidArgumentException('actor_instantiation_plan_invalid');
    }
    $keys = [];
    $cells = [];
    foreach ($placements as $placement) {
      if (!is_array($placement)) {
        throw new \InvalidArgumentException('actor_instantiation_placement_invalid');
      }
      $actor_id = $placement['actor_id'] ?? NULL;
      $version = $placement['version'] ?? NULL;
      $instance_key = $placement['instance_key'] ?? NULL;
      $name = $placement['name'] ?? NULL;
      $level = $placement['level'] ?? NULL;
      $cell = $placement['h3_index'] ?? NULL;
      if (!is_string($actor_id) || $actor_id === '' || trim($actor_id) !== $actor_id
        || !is_string($version) || $version === '' || trim($version) !== $version
        || !is_string($instance_key) || preg_match('/^[a-f0-9]{64}$/', $instance_key) !== 1
        || !is_string($name) || trim($name) === ''
        || !is_string($placement['description'] ?? NULL)
        || !is_int($level) || $level < -1 || $level > 30
        || !is_string($cell) || $cell === '' || strtolower(trim($cell)) !== $cell) {
        throw new \InvalidArgumentException('actor_instantiation_placement_invalid');
      }
      try {
        $resolution = H3SpatialHelper::h3CellResolution($cell);
      }
      catch (\InvalidArgumentException|\RuntimeException $e) {
        throw new \InvalidArgumentException('actor_instantiation_placement_invalid', 0, $e);
      }
      if ($resolution !== self::H3_RESOLUTION) {
        throw new \InvalidArgumentException('actor_instantiation_placement_invalid');
      }
      if (isset($keys[$instance_key]) || isset($cells[$cell])) {
        throw new \InvalidArgumentException('actor_instantiation_placement_duplicate');
      }
      $keys[$instance_key] = TRUE;
      $cells[$cell] = TRUE;
    }
    return $profile_id;
  }

  /**
   * Validate and index DG-027 source receipts and their candidates.
   *
   * @return array{receipts:list<array<string, mixed>>, profiles:list<string>, candidates:array<string, array<string, mixed>>, receipt_count:int}
   *   Validated source receipt data.
   */
  private function collectSourceReceipts(array $request): array {
    $input = $request['candidate_receipts']
      ?? $request['source_receipts']
      ?? $request['source_receipt']
      ?? $request['receipt']
      ?? NULL;
    if (!is_array($input) || $input === []) {
      throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
    }
    if (array_is_list($input)) {
      $receipts = $input;
    }
    elseif (array_key_exists('schema_version', $input)
      || array_key_exists('status', $input)
      || array_key_exists('candidates', $input)) {
      $receipts = [$input];
    }
    else {
      throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
    }

    $profiles = [];
    $candidates = [];
    foreach ($receipts as $receipt) {
      if (!is_array($receipt)
        || ($receipt['schema_version'] ?? NULL) !== ActorCandidateResolver::SCHEMA_VERSION
        || ($receipt['basis'] ?? NULL) !== ActorCandidateResolver::BASIS) {
        throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
      }
      $status = $receipt['status'] ?? NULL;
      if ($status === ActorCandidateResolver::STATUS_FALLBACK_GENERATION) {
        throw new \DomainException('actor_instantiation_fallback_generation_required');
      }
      if ($status !== ActorCandidateResolver::STATUS_CANONICAL) {
        throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
      }
      $evidence = $receipt['evidence'] ?? NULL;
      if (!is_array($evidence)) {
        throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
      }
      foreach (['model_prompt_used', 'mutation_performed', 'placement_performed', 'actor_instantiated'] as $flag) {
        if (($evidence[$flag] ?? NULL) !== FALSE) {
          throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
        }
      }
      if (array_key_exists('profile_id', $receipt) && $receipt['profile_id'] !== NULL) {
        if (!is_string($receipt['profile_id']) || trim($receipt['profile_id']) === '') {
          throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
        }
        $profiles[] = $receipt['profile_id'];
      }
      $list = $receipt['candidates'] ?? NULL;
      if (!is_array($list) || !array_is_list($list) || $list === []) {
        throw new \InvalidArgumentException('actor_instantiation_source_receipt_invalid');
      }
      foreach ($list as $candidate) {
        if (!is_array($candidate)) {
          throw new \InvalidArgumentException('actor_instantiation_source_candidate_invalid');
        }
        $actor_id = $candidate['actor_id'] ?? $candidate['definition_id'] ?? NULL;
        $version = $candidate['version'] ?? NULL;
        if (!is_string($actor_id) || $actor_id === '' || trim($actor_id) !== $actor_id
          || !is_string($version) || $version === '' || trim($version) !== $version
          || !is_int($candidate['level'] ?? NULL)
          || !is_string($candidate['name'] ?? NULL)
          || !is_string($candidate['description'] ?? NULL)) {
          throw new \InvalidArgumentException('actor_instantiation_source_candidate_invalid');
        }
        if (($candidate['hex_footprint'] ?? NULL) !== 1) {
          throw new \DomainException('actor_instantiation_multicell_not_supported:' . $actor_id);
        }
        $normalized = [
          'actor_id' => $actor_id,
          'version' => $version,
          'level' => $candidate['level'],
          'name' => $candidate['name'],
          'description' => $candidate['description'],
        ];
        $key = $actor_id . ':' . $version;
        if (isset($candidates[$key]) && $candidates[$key] !== $normalized) {
          throw new \InvalidArgumentException('actor_instantiation_source_candidate_duplicate:' . $key);
        }
        $candidates[$key] = $normalized;
      }
    }
    return [
      'receipts' => array_values($receipts),
      'profiles' => array_values(array_unique($profiles)),
      'candidates' => $candidates,
      'receipt_count' => count($receipts),
    ];
  }

  /**
   * Bind every planned placement back to its DG-027 source candidate.
   */
  private function assertSourceBinding(array $placements, array $candidates, ?string $plan_profile_id, array $profiles): void {
    if ($plan_profile_id !== NULL) {
      foreach ($profiles as $profile) {
        if ($profile !== $plan_profile_id) {
          throw new \InvalidArgumentException('actor_instantiation_source_profile_mismatch:' . $profile);
        }
      }
    }
    foreach ($placements as $placement) {
      $key = $placement['actor_id'] . ':' . $placement['version'];
      $candidate = $candidates[$key] ?? NULL;
      if ($candidate === NULL) {
        throw new \InvalidArgumentException('actor_instantiation_source_receipt_mismatch:' . $key);
      }
      if ($candidate['level'] !== $placement['level']
        || $candidate['name'] !== $placement['name']
        || $candidate['description'] !== $placement['description']) {
        throw new \InvalidArgumentException('actor_instantiation_plan_source_mismatch:' . $key);
      }
    }
  }

  /**
   * Validate canonical definition selection, version, type, and stat block.
   *
   * @return array<string, mixed>
   *   Validated canonical state data.
   */
  private function validateDefinition(array $placement): array {
    $key = $placement['actor_id'] . ':' . $placement['version'];
    $ref = $this->definitions->requireCanonicalDefinitionRef('actor', $placement['actor_id']);
    if (($ref['definition_id'] ?? NULL) !== $placement['actor_id']
      || !is_string($ref['version'] ?? NULL)
      || !self::versionsMatch($ref['version'], $placement['version'])) {
      throw new \UnexpectedValueException('actor_instantiation_definition_version_mismatch:' . $key);
    }
    $this->definitions->assertDefinitionSelectable('actor', $placement['actor_id']);
    $payload = $this->definitions->definitionPayload('actor', $placement['actor_id']);
    $state = $payload['state_data'] ?? NULL;
    if (!is_array($state)
      || ($payload['actor_id'] ?? NULL) !== $placement['actor_id']
      || ($payload['actor_type'] ?? NULL) !== 'npc'
      || !is_string($payload['version'] ?? NULL)
      || !self::versionsMatch($payload['version'], $placement['version'])) {
      throw new \UnexpectedValueException('actor_instantiation_definition_invalid:' . $key);
    }
    foreach (['hp_current', 'max_hp', 'ac', 'level'] as $field) {
      if (!is_int($state[$field] ?? NULL)) {
        throw new \UnexpectedValueException('actor_instantiation_definition_stat_missing:' . $key . ':' . $field);
      }
    }
    if (trim((string) ($state['portrait'] ?? $state['portrait_url'] ?? '')) === '') {
      $portrait = $this->portraits?->resolve((string) $placement['actor_id']);
      if ($portrait === NULL) {
        throw new \UnexpectedValueException('actor_instantiation_definition_portrait_missing:' . $key);
      }
      $state['portrait'] = $portrait;
    }
    return $state;
  }

  /**
   * Verify campaign map scope resolves uniquely to the requested district.
   */
  private function assertMap(int $campaign_id, string $runtime_district_id, string $world_id, int $level_id): void {
    $rows = $this->database->select('dc_campaign_maps', 'm')->fields('m', ['world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_district_id)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (!is_array($rows) || count($rows) !== 1
      || ($rows[0]['world_id'] ?? NULL) !== $world_id
      || (int) ($rows[0]['level_id'] ?? -999) !== $level_id) {
      throw new \RuntimeException('actor_instantiation_map_invalid');
    }
  }

  /**
   * Resolve the campaign owner principal UID.
   */
  private function campaignOwner(int $campaign_id): int {
    $owner = $this->database->select('dc_campaigns', 'c')->fields('c', ['uid'])
      ->condition('id', $campaign_id)->range(0, 1)->execute()->fetchField();
    if ((int) $owner <= 0) {
      throw new \RuntimeException('actor_instantiation_campaign_owner_missing');
    }
    return (int) $owner;
  }

  /**
   * Load campaign actors on the target world/level indexed by instance ID.
   *
   * @return array<string, array<string, mixed>>
   *   Existing actor rows keyed by instance_id.
   */
  private function existingActors(int $campaign_id, string $world_id, int $level_id): array {
    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'instance_id', 'uuid', 'position_h3', 'state_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('position_world_id', $world_id)
      ->condition('position_level_id', $level_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $existing = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
      if (!is_array($row) || !is_string($row['instance_id'] ?? NULL) || $row['instance_id'] === '') {
        continue;
      }
      $existing[$row['instance_id']] = $row;
    }
    return $existing;
  }

  /**
   * Verify each placement cell is free or already owned by its instance.
   */
  private function assertCellsAvailable(array $validated, array $existing): void {
    foreach ($validated as $item) {
      $placement = $item['placement'];
      $instance_id = $item['instance_id'];
      if (isset($existing[$instance_id])) {
        $row = $existing[$instance_id];
        $state = json_decode((string) ($row['state_data'] ?? ''), TRUE);
        if (($row['position_h3'] ?? NULL) !== $placement['h3_index']
          || !is_array($state)
          || ($state['source_canonical_actor_id'] ?? NULL) !== $placement['actor_id']
          || !is_string($state['source_canonical_actor_version'] ?? NULL)
          || !self::versionsMatch($state['source_canonical_actor_version'], $placement['version'])
          || (int) ($row['id'] ?? 0) <= 0) {
          throw new \RuntimeException('actor_instantiation_instance_conflict:' . $instance_id);
        }
      }
      foreach ($existing as $other_id => $row) {
        if ($other_id === $instance_id) {
          continue;
        }
        if (($row['position_h3'] ?? NULL) === $placement['h3_index']) {
          throw new \RuntimeException('actor_instantiation_cell_occupied:' . $placement['h3_index']);
        }
      }
    }
  }

  private static function versionsMatch(string $left, string $right): bool {
    $left = trim($left);
    $right = trim($right);
    if ($left === '' || $right === '') {
      return FALSE;
    }
    if ($left === $right) {
      return TRUE;
    }
    $left_semver = self::semanticVersion($left);
    $right_semver = self::semanticVersion($right);
    return $left_semver !== NULL && $right_semver !== NULL && $left_semver === $right_semver;
  }

  private static function semanticVersion(string $version): ?string {
    if (preg_match('/^\d+\.\d+\.\d+$/', $version) === 1) {
      return $version;
    }
    if (preg_match('/^(\d+)\.(\d+)$/', $version, $matches) === 1) {
      return $matches[1] . '.' . $matches[2] . '.0';
    }
    return NULL;
  }

  private static function nullableString(mixed $value): ?string {
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  private static function encode(array $value): string {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }

  private static function hash(array $value): string {
    return hash('sha256', self::encode($value));
  }

}
