<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Pure DG-028 deterministic district actor placement planner.
 *
 * Consumes DG-027 ActorCandidateResolver receipts, district cells, seed, and
 * canonical profile. It filters cells to legal R14 placement destinations,
 * derives an explicit actor count from DistrictPopulationPlanner::target(),
 * and delegates placement selection to DistrictPopulationPlanner::plan().
 * It never queries storage, invokes a model, instantiates actors, or mutates
 * district/actor state.
 *
 * Request contract:
 * - candidate_receipts (or receipts/receipt): one DG-027 resolution receipt
 *   or a list of receipts. Receipts must have schema_version
 *   actor-candidate-resolution-v1. A canonical receipt contributes its
 *   candidates; a fallback_generation receipt fails explicitly with
 *   actor_placement_fallback_generation_required because placement cannot run
 *   before canonical actors exist. If a receipt carries profile_id it must
 *   resolve to the request profile.
 * - cells (or layout): either a list of R14 cell descriptors or a district
 *   layout array containing cells plus protected_cells, obstacles,
 *   entrance_cell, transition_cells, and optional stairs. A descriptor is a
 *   canonical lowercase R14 index string or an array with h3_index and
 *   optional passable, terrain_type, role, occupied, protected, stairs,
 *   elevation_status, elevation_valid, and elevation_ft fields.
 * - seed: nonblank trimmed string up to 256 bytes, passed unchanged to
 *   DistrictPopulationPlanner so placement matches the existing seed domain.
 * - profile (or profile_id): canonical district profile ID or alias.
 * - party_level: integer 1..30 used by DistrictPopulationPlanner::target().
 * - exclusions (optional): map containing lists of canonical R14 cell IDs
 *   under occupied_cells, protected_cells, stair_cells, and
 *   invalid_elevation_cells.
 *
 * Legal cell rules:
 * - Cells are canonical lowercase R14 H3 indexes. Malformed, non-R14, or
 *   duplicate descriptors fail with InvalidArgumentException rather than
 *   being silently dropped.
 * - Excluded reasons are evaluated in this fixed order: impassable (passable
 *   false, wall terrain/role, or layout obstacle), occupied (occupied flag or
 *   occupied_cells), protected (protected flag, protected_cells, entrance,
 *   transition cells, or protected_cells exclusion), stairs (stairs terrain,
 *   role, flag, layout stairs, or stair_cells), invalid_elevation
 *   (elevation_valid false, non-ready elevation_status, unparseable
 *   elevation_ft, or invalid_elevation_cells).
 * - A cell is legal when it is none of the above. Available cells are sorted
 *   lexically before delegation, making the plan independent of input order.
 *
 * Output:
 * - schema_version actor-placement-plan-v1, basis actor_placement_planner_v1,
 *   status planned, canonical profile_id, seed, party_level, target receipt,
 *   actor_count, placements from DistrictPopulationPlanner::plan(), sorted
 *   legal_cells, excluded cell lists and counts per reason, and evidence flags
 *   confirming no model prompt, actor instantiation, mutation, or materialized
 *   placement occurred.
 *
 * Exceptions:
 * - InvalidArgumentException with actor_placement_* or
 *   district_population_definition_invalid/duplicate_definition errors for
 *   malformed request, receipt, profile, candidate, cell, or exclusion data.
 * - DomainException with district_population_multicell_actor_not_supported
 *   for unsupported actor footprints,
 *   actor_placement_fallback_generation_required for unresolved fallback
 *   receipts, and district_population_insufficient_legal_cells when fewer
 *   legal cells than the target actor count remain.
 */
final class ActorPlacementPlanner {

  public const SCHEMA_VERSION = 'actor-placement-plan-v1';
  public const BASIS = 'actor_placement_planner_v1';
  public const STATUS_PLANNED = 'planned';

  public const EXCLUSION_IMPASSABLE = 'impassable';
  public const EXCLUSION_OCCUPIED = 'occupied';
  public const EXCLUSION_PROTECTED = 'protected';
  public const EXCLUSION_STAIRS = 'stairs';
  public const EXCLUSION_INVALID_ELEVATION = 'invalid_elevation';

  public const EXCLUSION_REASONS = [
    self::EXCLUSION_IMPASSABLE,
    self::EXCLUSION_OCCUPIED,
    self::EXCLUSION_PROTECTED,
    self::EXCLUSION_STAIRS,
    self::EXCLUSION_INVALID_ELEVATION,
  ];

  public const EXCLUSION_KEYS = [
    'occupied_cells' => self::EXCLUSION_OCCUPIED,
    'protected_cells' => self::EXCLUSION_PROTECTED,
    'stair_cells' => self::EXCLUSION_STAIRS,
    'invalid_elevation_cells' => self::EXCLUSION_INVALID_ELEVATION,
  ];

  public const VALID_ELEVATION_STATUSES = ['ready', 'valid', 'resolved'];

  /**
   * Plan deterministic actor placements without mutating any state.
   *
   * @param array<string, mixed> $request
   *   Placement request documented on the class.
   *
   * @return array<string, mixed>
   *   Placement plan receipt.
   */
  public static function plan(array $request): array {
    $profile_input = $request['profile'] ?? $request['profile_id'] ?? NULL;
    if (!is_string($profile_input)) {
      throw new \InvalidArgumentException('actor_placement_input_invalid');
    }
    try {
      $profile_id = DistrictProfileRegistry::canonicalize($profile_input);
    }
    catch (\InvalidArgumentException $e) {
      throw new \InvalidArgumentException('actor_placement_profile_invalid', 0, $e);
    }

    $seed = $request['seed'] ?? NULL;
    $party_level = $request['party_level'] ?? NULL;
    if (!is_string($seed) || !is_int($party_level)) {
      throw new \InvalidArgumentException('actor_placement_input_invalid');
    }

    if (array_key_exists('candidate_receipts', $request)) {
      $receipt_input = $request['candidate_receipts'];
    }
    elseif (array_key_exists('receipts', $request)) {
      $receipt_input = $request['receipts'];
    }
    elseif (array_key_exists('receipt', $request)) {
      $receipt_input = $request['receipt'];
    }
    else {
      throw new \InvalidArgumentException('actor_placement_input_invalid');
    }
    if (!is_array($receipt_input)) {
      throw new \InvalidArgumentException('actor_placement_receipt_invalid');
    }

    [$candidates, $receipt_count] = self::collectCandidates($receipt_input, $profile_id);
    $target = DistrictPopulationPlanner::target($party_level, $seed);

    if (array_key_exists('cells', $request)) {
      $cell_input = $request['cells'];
    }
    elseif (array_key_exists('layout', $request)) {
      $cell_input = $request['layout'];
    }
    else {
      throw new \InvalidArgumentException('actor_placement_input_invalid');
    }
    if (!is_array($cell_input)) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }

    $exclusions = $request['exclusions'] ?? [];
    if (!is_array($exclusions)) {
      throw new \InvalidArgumentException('actor_placement_exclusions_invalid');
    }

    $filtered = self::filterCells($cell_input, $exclusions, $profile_id, $receipt_count);
    $plan = DistrictPopulationPlanner::plan(
      $target['actor_count'],
      $candidates,
      $filtered['legal_cells'],
      $seed
    );

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'status' => self::STATUS_PLANNED,
      'profile_id' => $profile_id,
      'seed' => $seed,
      'party_level' => $party_level,
      'target' => $target,
      'actor_count' => $plan['actor_count'],
      'placements' => $plan['placements'],
      'legal_cells' => $filtered['legal_cells'],
      'legal_cell_count' => count($filtered['legal_cells']),
      'excluded' => $filtered['excluded'],
      'excluded_counts' => $filtered['excluded_counts'],
      'evidence' => [
        'candidate_receipts' => $filtered['receipt_count'],
        'canonical_candidates' => count($candidates),
        'input_cells' => $filtered['input_cell_count'],
        'legal_cells' => count($filtered['legal_cells']),
        'excluded_cells' => $filtered['excluded_count'],
        'excluded_by_reason' => $filtered['excluded_counts'],
        'placement_count' => count($plan['placements']),
        'planner' => DistrictPopulationPlanner::class,
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
        'placement_performed' => FALSE,
        'actor_instantiated' => FALSE,
      ],
    ];
  }

  /**
   * Collect, profile-check, de-duplicate, and sort canonical candidates.
   *
   * @return array{0:list<array{actor_id:string, version:mixed, level:mixed, name:mixed, description:mixed, hex_footprint:mixed}>, 1:int}
   *   Normalized canonical candidate definitions sorted by key, and receipt count.
   */
  private static function collectCandidates(array $receipt_input, string $profile_id): array {
    $receipts = self::receiptList($receipt_input);
    $by_key = [];
    foreach ($receipts as $receipt) {
      if (!is_array($receipt)
        || ($receipt['schema_version'] ?? NULL) !== ActorCandidateResolver::SCHEMA_VERSION) {
        throw new \InvalidArgumentException('actor_placement_receipt_invalid');
      }
      $status = $receipt['status'] ?? NULL;
      if ($status === ActorCandidateResolver::STATUS_FALLBACK_GENERATION) {
        throw new \DomainException('actor_placement_fallback_generation_required');
      }
      if ($status !== ActorCandidateResolver::STATUS_CANONICAL) {
        throw new \InvalidArgumentException('actor_placement_receipt_invalid');
      }

      $receipt_profile = $receipt['profile_id'] ?? NULL;
      if ($receipt_profile !== NULL) {
        if (!is_string($receipt_profile)) {
          throw new \InvalidArgumentException('actor_placement_receipt_profile_invalid');
        }
        try {
          $canonical_receipt_profile = DistrictProfileRegistry::canonicalize($receipt_profile);
        }
        catch (\InvalidArgumentException $e) {
          throw new \InvalidArgumentException('actor_placement_receipt_profile_invalid', 0, $e);
        }
        if ($canonical_receipt_profile !== $profile_id) {
          throw new \InvalidArgumentException('actor_placement_receipt_profile_mismatch:' . $receipt_profile);
        }
      }

      $receipt_candidates = $receipt['candidates'] ?? NULL;
      if (!is_array($receipt_candidates) || !array_is_list($receipt_candidates)
        || $receipt_candidates === []) {
        throw new \InvalidArgumentException('actor_placement_receipt_invalid');
      }

      foreach ($receipt_candidates as $candidate) {
        if (!is_array($candidate)) {
          throw new \InvalidArgumentException('actor_placement_candidate_invalid');
        }
        $actor_id = $candidate['actor_id'] ?? $candidate['definition_id'] ?? NULL;
        $version = $candidate['version'] ?? NULL;
        if (!is_string($actor_id) || trim($actor_id) === ''
          || !is_string($version) || trim($version) === '') {
          throw new \InvalidArgumentException('actor_placement_candidate_invalid');
        }
        $normalized = [
          'actor_id' => $actor_id,
          'version' => $version,
          'level' => $candidate['level'] ?? NULL,
          'name' => $candidate['name'] ?? NULL,
          'description' => $candidate['description'] ?? NULL,
          'hex_footprint' => $candidate['hex_footprint'] ?? NULL,
        ];
        $key = $normalized['actor_id'] . ':' . $normalized['version'];
        if (isset($by_key[$key])) {
          if ($by_key[$key] !== $normalized) {
            throw new \InvalidArgumentException('actor_placement_duplicate_candidate:' . $key);
          }
          continue;
        }
        $by_key[$key] = $normalized;
      }
    }
    if ($by_key === []) {
      throw new \InvalidArgumentException('actor_placement_receipt_invalid');
    }

    ksort($by_key, SORT_STRING);
    foreach ($by_key as $normalized) {
      if ($normalized['hex_footprint'] !== 1) {
        throw new \DomainException('district_population_multicell_actor_not_supported:' . $normalized['actor_id']);
      }
    }
    return [array_values($by_key), count($receipts)];
  }

  /**
   * @return list<mixed>
   *   Receipt list preserving caller order.
   */
  private static function receiptList(array $receipt_input): array {
    if ($receipt_input === []) {
      throw new \InvalidArgumentException('actor_placement_receipt_invalid');
    }
    if (array_is_list($receipt_input)) {
      return $receipt_input;
    }
    if (array_key_exists('schema_version', $receipt_input)
      || array_key_exists('status', $receipt_input)
      || array_key_exists('candidates', $receipt_input)) {
      return [$receipt_input];
    }
    throw new \InvalidArgumentException('actor_placement_receipt_invalid');
  }

  /**
   * Normalize cells/layout and split them into legal and excluded sets.
   *
   * @return array<string, mixed>
   *   Legal cells, excluded lists/counts, and evidence counters.
   */
  private static function filterCells(array $cell_input, array $exclusions, string $profile_id, int $receipt_count): array {
    $layout = !array_is_list($cell_input) && array_key_exists('cells', $cell_input);
    $raw_cells = $layout ? $cell_input['cells'] : $cell_input;
    if (!is_array($raw_cells) || !array_is_list($raw_cells)) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }

    $occupied = [];
    $protected = [];
    $stairs = [];
    $invalid_elevation = [];

    if ($layout) {
      if (array_key_exists('profile', $cell_input) && $cell_input['profile'] !== NULL) {
        if (!is_string($cell_input['profile'])) {
          throw new \InvalidArgumentException('actor_placement_layout_invalid');
        }
        try {
          $layout_profile = DistrictProfileRegistry::canonicalize($cell_input['profile']);
        }
        catch (\InvalidArgumentException $e) {
          throw new \InvalidArgumentException('actor_placement_layout_invalid', 0, $e);
        }
        if ($layout_profile !== $profile_id) {
          throw new \InvalidArgumentException('actor_placement_layout_profile_mismatch');
        }
      }

      self::addCellList($cell_input['protected_cells'] ?? [], $protected, 'protected_cells');
      if (array_key_exists('entrance_cell', $cell_input) && $cell_input['entrance_cell'] !== NULL) {
        $protected[self::assertCell($cell_input['entrance_cell'])] = TRUE;
      }
      self::addCellList($cell_input['transition_cells'] ?? [], $protected, 'transition_cells');

      $obstacles = [];
      $raw_obstacles = $cell_input['obstacles'] ?? [];
      if (!is_array($raw_obstacles) || !array_is_list($raw_obstacles)) {
        throw new \InvalidArgumentException('actor_placement_layout_invalid');
      }
      foreach ($raw_obstacles as $obstacle) {
        if (is_string($obstacle)) {
          $obstacles[self::assertCell($obstacle)] = TRUE;
        }
        elseif (is_array($obstacle) && is_string($obstacle['h3_index'] ?? NULL)) {
          $obstacles[self::assertCell($obstacle['h3_index'])] = TRUE;
        }
        else {
          throw new \InvalidArgumentException('actor_placement_layout_invalid');
        }
      }
      if (array_key_exists('stairs', $cell_input) && $cell_input['stairs'] !== NULL) {
        self::addNestedCells($cell_input['stairs'], $stairs);
      }
    }
    else {
      $obstacles = [];
    }

    foreach ($exclusions as $key => $ids) {
      if (!is_string($key) || !isset(self::EXCLUSION_KEYS[$key])) {
        throw new \InvalidArgumentException('actor_placement_exclusions_invalid');
      }
      if (!is_array($ids) || !array_is_list($ids)) {
        throw new \InvalidArgumentException('actor_placement_exclusions_invalid');
      }
      foreach ($ids as $id) {
        $cell_id = self::assertCell($id);
        switch (self::EXCLUSION_KEYS[$key]) {
          case self::EXCLUSION_OCCUPIED:
            $occupied[$cell_id] = TRUE;
            break;

          case self::EXCLUSION_PROTECTED:
            $protected[$cell_id] = TRUE;
            break;

          case self::EXCLUSION_STAIRS:
            $stairs[$cell_id] = TRUE;
            break;

          case self::EXCLUSION_INVALID_ELEVATION:
            $invalid_elevation[$cell_id] = TRUE;
            break;
        }
      }
    }

    $excluded = array_fill_keys(self::EXCLUSION_REASONS, []);
    $seen = [];
    $legal_cells = [];
    foreach ($raw_cells as $raw_cell) {
      $cell = self::normalizeCell($raw_cell);
      $id = $cell['h3_index'];
      if (isset($seen[$id])) {
        throw new \InvalidArgumentException('actor_placement_duplicate_cell:' . $id);
      }
      $seen[$id] = TRUE;

      $terrain = strtolower(trim((string) ($cell['terrain_type'] ?? '')));
      $role = strtolower(trim((string) ($cell['role'] ?? '')));
      $explicit_passable = $cell['passable'] ?? NULL;
      if ($explicit_passable !== NULL) {
        $passable = $explicit_passable;
      }
      else {
        $passable = $terrain !== 'wall' && $role !== 'wall';
      }

      $reason = NULL;
      if (isset($obstacles[$id]) || !$passable) {
        $reason = self::EXCLUSION_IMPASSABLE;
      }
      elseif (isset($occupied[$id]) || ($cell['occupied'] ?? FALSE)) {
        $reason = self::EXCLUSION_OCCUPIED;
      }
      elseif (isset($protected[$id]) || ($cell['protected'] ?? FALSE)) {
        $reason = self::EXCLUSION_PROTECTED;
      }
      elseif (isset($stairs[$id]) || $terrain === 'stairs' || $role === 'stairs'
        || ($cell['stairs'] ?? FALSE)) {
        $reason = self::EXCLUSION_STAIRS;
      }
      elseif (self::invalidElevation($cell, isset($invalid_elevation[$id]))) {
        $reason = self::EXCLUSION_INVALID_ELEVATION;
      }

      if ($reason === NULL) {
        $legal_cells[] = $id;
      }
      else {
        $excluded[$reason][] = $id;
      }
    }

    sort($legal_cells, SORT_STRING);
    $counts = [];
    $excluded_count = 0;
    foreach (self::EXCLUSION_REASONS as $reason) {
      sort($excluded[$reason], SORT_STRING);
      $counts[$reason] = count($excluded[$reason]);
      $excluded_count += $counts[$reason];
    }

    return [
      'legal_cells' => $legal_cells,
      'excluded' => $excluded,
      'excluded_counts' => $counts,
      'excluded_count' => $excluded_count,
      'input_cell_count' => count($seen),
      'receipt_count' => $receipt_count,
    ];
  }

  /**
   * Validate and normalize one cell descriptor.
   *
   * @return array<string, mixed>
   *   Normalized descriptor with h3_index.
   */
  private static function normalizeCell(mixed $raw_cell): array {
    if (is_string($raw_cell)) {
      return ['h3_index' => self::assertCell($raw_cell)];
    }
    if (!is_array($raw_cell)) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }
    if (!is_string($raw_cell['h3_index'] ?? NULL)) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }
    $cell = ['h3_index' => self::assertCell($raw_cell['h3_index'])];
    foreach (['passable', 'occupied', 'protected', 'stairs', 'elevation_valid'] as $bool_key) {
      if (array_key_exists($bool_key, $raw_cell)) {
        if (!is_bool($raw_cell[$bool_key])) {
          throw new \InvalidArgumentException('actor_placement_cell_invalid');
        }
        $cell[$bool_key] = $raw_cell[$bool_key];
      }
    }
    foreach (['terrain_type', 'role', 'elevation_status'] as $string_key) {
      if (array_key_exists($string_key, $raw_cell)) {
        if (!is_string($raw_cell[$string_key])) {
          throw new \InvalidArgumentException('actor_placement_cell_invalid');
        }
        $cell[$string_key] = $raw_cell[$string_key];
      }
    }
    if (array_key_exists('elevation_ft', $raw_cell)) {
      $cell['elevation_ft'] = $raw_cell['elevation_ft'];
    }
    return $cell;
  }

  /**
   * Evaluate elevation metadata; unparseable metadata marks cell invalid.
   */
  private static function invalidElevation(array $cell, bool $explicit_invalid): bool {
    if ($explicit_invalid || ($cell['elevation_valid'] ?? TRUE) === FALSE) {
      return TRUE;
    }
    if (array_key_exists('elevation_status', $cell)) {
      $status = strtolower(trim($cell['elevation_status']));
      if (!in_array($status, self::VALID_ELEVATION_STATUSES, TRUE)) {
        return TRUE;
      }
    }
    if (array_key_exists('elevation_ft', $cell)) {
      $value = $cell['elevation_ft'];
      if (is_int($value)) {
        return FALSE;
      }
      if (is_float($value)) {
        return !is_finite($value);
      }
      if (is_string($value)) {
        return !is_numeric($value) || !is_finite((float) $value);
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Validate a canonical lowercase R14 H3 cell ID.
   */
  private static function assertCell(mixed $cell): string {
    if (!is_string($cell) || $cell === '' || strtolower(trim($cell)) !== $cell) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }
    try {
      $resolution = H3SpatialHelper::h3CellResolution($cell);
    }
    catch (\InvalidArgumentException|\RuntimeException $e) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid', 0, $e);
    }
    if ($resolution !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      throw new \InvalidArgumentException('actor_placement_cell_invalid');
    }
    return $cell;
  }

  /**
   * Add a list of cell IDs to an exclusion set.
   */
  private static function addCellList(mixed $ids, array &$set, string $field): void {
    if (!is_array($ids) || !array_is_list($ids)) {
      throw new \InvalidArgumentException('actor_placement_layout_invalid:' . $field);
    }
    foreach ($ids as $id) {
      $set[self::assertCell($id)] = TRUE;
    }
  }

  /**
   * Add cell IDs from a string, flat list, or nested map/list layout.
   */
  private static function addNestedCells(mixed $value, array &$set): void {
    if (is_string($value)) {
      $set[self::assertCell($value)] = TRUE;
      return;
    }
    if (!is_array($value)) {
      throw new \InvalidArgumentException('actor_placement_layout_invalid:stairs');
    }
    foreach ($value as $item) {
      self::addNestedCells($item, $set);
    }
  }

}
