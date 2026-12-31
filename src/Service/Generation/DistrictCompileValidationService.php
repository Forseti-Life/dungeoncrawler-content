<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Geometry\DistrictLevelTransition;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Read-only pre-publish validation for generated district compile output (DG-024).
 *
 * The service delegates compile flattening to DistrictSurfaceCompiler and
 * vertical marker extraction to DistrictLevelTransition, then emits blocker
 * receipts for R10/R14 ownership, elevation, ports, rooms, and vertical
 * transitions. It never mutates drafts, publishes, or writes canonical/H3 data.
 */
final class DistrictCompileValidationService {

  public const SCHEMA_VERSION = 'district-compile-validation-v1';
  public const BASIS = 'district_compile_validation_v1';

  public const CATEGORIES = [
    'r10_r14_ownership',
    'elevation',
    'ports',
    'rooms',
    'vertical_transitions',
    'traversability',
    'boundary_elevation',
  ];

  private const IMPASSABLE_TERRAINS = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];


  public function __construct(
    private readonly ?DungeonEditorService $editor = NULL,
    private readonly ?DungeonCommandPlanApplier $applier = NULL,
  ) {}

  /**
   * Validates compile readiness for one district aggregate and room payloads.
   *
   * @param array<string, mixed> $dungeon
   *   Canonical district aggregate.
   * @param array<string, array<string, mixed>> $rooms_by_placement
   *   Room payloads keyed by placement_id.
   * @param array<string, mixed> $options
   *   Optional surface_id, skip_editor_validation, editor_findings,
   *   r14_elevations, base_overrides, placed_overrides, upper, and
   *   neighbor_r14_elevations (R14 h3_index => elevation_ft for committed
   *   canon outside the district), neighbor_r14_passable, and
   *   neighbor_r14_locked, used by the boundary continuity check.
   *
   * @return array<string, mixed>
   *   Blocker receipt without writes.
   */
  public function validate(array $dungeon, array $rooms_by_placement, array $options = []): array {
    $district_id = is_string($dungeon['dungeon_id'] ?? NULL) ? $dungeon['dungeon_id'] : '';
    $surface_id = is_string($options['surface_id'] ?? NULL) && $options['surface_id'] !== ''
      ? $options['surface_id']
      : DistrictSurfaceCompiler::districtSurfaceId($dungeon, json_encode($dungeon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    $blockers = [];
    $warnings = [];
    $editor_summary = [
      'called' => FALSE,
      'is_valid' => NULL,
      'finding_count' => 0,
    ];

    $effective_rooms = DistrictSurfaceCompiler::applyHexOverrides($dungeon, $rooms_by_placement);

    $this->collectEditorFindings($dungeon, $options, $blockers, $warnings, $editor_summary);
    $this->checkRooms($dungeon, $effective_rooms, $blockers);

    $surface = NULL;
    $compile_attempted = TRUE;
    try {
      $surface = DistrictSurfaceCompiler::compile($dungeon, $effective_rooms, $surface_id);
    }
    catch (\InvalidArgumentException | \UnexpectedValueException $exception) {
      $this->addCompileFailure($exception->getMessage(), $district_id, $blockers);
    }

    if (is_array($surface)) {
      $this->checkOwnership($surface, $dungeon, $blockers);
      $this->checkCompiledPorts($surface, $blockers);
    }

    $this->checkPorts($dungeon, $effective_rooms, $surface, $blockers);
    $this->checkElevations($dungeon, $effective_rooms, $surface, $options, $blockers);
    $this->checkVerticalTransitions($dungeon, $effective_rooms, $options, $blockers);
    if (is_array($surface)) {
      $has_ground = $this->hasGroundPlacement($dungeon, $effective_rooms);
      $this->checkTraversability($surface, $dungeon, $blockers, $has_ground);
      $this->checkBoundaryElevations($surface, $options, $blockers, $has_ground);
    }

    $blockers = $this->dedupeFindings($blockers);
    $warnings = $this->dedupeFindings($warnings);

    return $this->receipt($dungeon, $surface_id, $surface, $blockers, $warnings, $editor_summary, [
      'compile_attempted' => $compile_attempted,
      'simulation_only' => FALSE,
    ]);
  }

  /**
   * Simulates a DG-023 command plan and validates its projected dungeon without applying it.
   *
   * @param array<string, mixed> $plan
   *   Canonical dungeon layout command plan.
   * @param array<string, array<string, mixed>> $rooms_by_placement
   *   Room payloads keyed by placement_id.
   * @param array<string, mixed> $options
   *   Validation options plus optional dungeon, profile, and editor_findings.
   *
   * @return array<string, mixed>
   *   Blocker receipt including plan simulation summary without writes.
   */
  public function validatePlan(array $plan, array $rooms_by_placement, array $options = []): array {
    $district_id = is_string($options['dungeon']['dungeon_id'] ?? NULL)
      ? (string) $options['dungeon']['dungeon_id']
      : '';
    $surface_id = is_string($options['surface_id'] ?? NULL) && $options['surface_id'] !== ''
      ? $options['surface_id']
      : DistrictSurfaceCompiler::districtSurfaceId($options['dungeon'] ?? [], json_encode($options['dungeon'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    $blockers = [];
    $warnings = [];
    $editor_summary = ['called' => FALSE, 'is_valid' => NULL, 'finding_count' => 0];
    $applier = $this->applier;
    if ($applier === NULL && $this->editor !== NULL) {
      $applier = new DungeonCommandPlanApplier($this->editor);
    }
    if ($applier === NULL) {
      $blockers[] = $this->blocker(
        'error',
        'district_compile_editor_unavailable',
        'rooms',
        'Plan simulation requires a DungeonEditorService or DungeonCommandPlanApplier.',
        [],
        'service',
      );
      return $this->receipt($options['dungeon'] ?? [], $surface_id, NULL, $blockers, $warnings, $editor_summary, [
        'compile_attempted' => FALSE,
        'simulation_only' => TRUE,
      ]);
    }

    try {
      $plan_receipt = $applier->simulatePlan($plan, is_string($options['profile'] ?? NULL) ? $options['profile'] : 'editing');
    }
    catch (\Throwable $exception) {
      $blockers[] = $this->blocker(
        'error',
        'district_compile_plan_invalid',
        'rooms',
        'Command plan simulation failed: ' . $exception->getMessage(),
        [],
        'plan_simulation',
      );
      return $this->receipt($options['dungeon'] ?? [], $surface_id, NULL, $blockers, $warnings, $editor_summary, [
        'compile_attempted' => FALSE,
        'simulation_only' => TRUE,
      ]);
    }

    $dungeon = $options['dungeon'] ?? NULL;
    if (!is_array($dungeon)) {
      $dungeon = $plan_receipt['dungeon'] ?? NULL;
    }
    if (!is_array($dungeon)) {
      $blockers[] = $this->blocker(
        'error',
        'district_compile_dungeon_missing',
        'rooms',
        'Simulated plan did not expose a projected dungeon for compile validation.',
        [],
        'plan_simulation',
      );
      $receipt = $this->receipt([], $surface_id, NULL, $blockers, $warnings, $editor_summary, [
        'compile_attempted' => FALSE,
        'simulation_only' => TRUE,
      ]);
      $receipt['plan'] = $this->planSummary($plan_receipt);
      return $receipt;
    }

    $validation_options = $options;
    $validation_options['skip_editor_validation'] = TRUE;
    $receipt = $this->validate($dungeon, $rooms_by_placement, $validation_options);

    $simulation_findings = $plan_receipt['validation']['findings'] ?? [];
    if (is_array($plan_receipt['validation'] ?? NULL)
      && ($plan_receipt['validation']['is_valid'] ?? TRUE) === FALSE
      && is_array($simulation_findings)) {
      $plan_blockers = [];
      $plan_warnings = [];
      foreach ($simulation_findings as $finding) {
        if (is_array($finding)) {
          $this->addMappedFinding($finding, $plan_blockers, $plan_warnings, 'plan_simulation');
        }
      }
      if ($plan_blockers !== [] || $plan_warnings !== []) {
        $combined_blockers = array_merge($receipt['blockers'], $plan_blockers);
        $combined_warnings = array_merge($receipt['warnings'], $plan_warnings);
        $receipt = $this->receipt($dungeon, (string) $receipt['surface_id'], NULL, $combined_blockers, $combined_warnings, $receipt['editor_validation'], [
          'compile_attempted' => (bool) $receipt['evidence']['compile_attempted'],
          'simulation_only' => TRUE,
        ]);
        if (isset($plan_receipt['plan']) === FALSE) {
          $receipt['surface'] = $this->surfaceSummary($this->compiledSurface($dungeon, $rooms_by_placement, (string) $receipt['surface_id']));
        }
      }
      else {
        $receipt['blockers'] = $combined_blockers;
        $receipt['warnings'] = $combined_warnings;
      }
    }

    $receipt['evidence']['simulation_only'] = TRUE;
    $receipt['evidence']['draft_mutated'] = FALSE;
    $receipt['evidence']['published'] = FALSE;
    $receipt['plan'] = $this->planSummary($plan_receipt);
    $receipt['plan']['validation'] = $this->summarizeValidation($plan_receipt['validation'] ?? []);
    return $receipt;
  }

  /**
   * Calls editor validation when available and maps findings into blockers.
   */
  private function collectEditorFindings(array $dungeon, array $options, array &$blockers, array &$warnings, array &$summary): void {
    $findings = NULL;
    if (array_key_exists('editor_findings', $options)) {
      $findings = is_array($options['editor_findings']) ? $options['editor_findings'] : [];
      $summary['called'] = FALSE;
    }
    elseif (!empty($options['skip_editor_validation']) || $this->editor === NULL) {
      return;
    }
    else {
      $summary['called'] = TRUE;
      try {
        $result = $this->editor->validateAggregate(['dungeon' => $dungeon], 'publication', 'publication');
        $findings = is_array($result['findings'] ?? NULL) ? $result['findings'] : [];
        $summary['is_valid'] = isset($result['is_valid']) ? (bool) $result['is_valid'] : NULL;
        $summary['finding_count'] = count($findings);
      }
      catch (\Throwable $exception) {
        $messages = [];
        if (method_exists($exception, 'getFindings')) {
          $messages = (array) $exception->getFindings();
        }
        if ($messages === []) {
          $blockers[] = $this->blocker(
            'error',
            'district_compile_editor_error',
            'rooms',
            'Editor validation failed: ' . $exception->getMessage(),
            [],
            'editor_validation',
          );
          $summary['is_valid'] = FALSE;
          return;
        }
        $findings = $messages;
        $summary['is_valid'] = FALSE;
        $summary['finding_count'] = count($findings);
      }
    }
    if (!is_array($findings)) {
      return;
    }
    foreach ($findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $this->addMappedFinding($finding, $blockers, $warnings, 'editor_validation');
    }
  }

  /**
   * Maps a finding from editor validation or plan simulation into receipt blockers.
   */
  private function addMappedFinding(array $finding, array &$blockers, array &$warnings, string $source): void {
    $code = is_string($finding['code'] ?? NULL) ? $finding['code'] : '';
    if (in_array($code, ['district_surface_not_compiled', 'district_surface_not_published'], TRUE)) {
      return;
    }
    $severity = is_string($finding['severity'] ?? NULL) ? strtolower($finding['severity']) : 'error';
    if ($severity === 'info') {
      return;
    }
    $message = is_string($finding['message'] ?? NULL) ? $finding['message'] : $code;
    $category = $this->categoryForFinding($code, $message);
    $subjects = is_array($finding['subjects'] ?? NULL) ? $finding['subjects'] : [];
    $blocker = $this->blocker(
      $severity === 'warning' ? 'warning' : 'error',
      $code !== '' ? $code : 'district_compile_editor_invalid',
      $category,
      $message,
      $subjects,
      $source,
    );
    if ($severity === 'warning') {
      $warnings[] = $blocker;
    }
    else {
      $blockers[] = $blocker;
    }
  }

  private function categoryForFinding(string $code, string $message): string {
    $text = strtolower($code . ' ' . $message);
    if (str_starts_with($code, 'district_level_transition_') || str_contains($text, 'vertical') || str_contains($text, 'level_transition')) {
      return 'vertical_transitions';
    }
    if (str_contains($text, 'r10') || str_contains($text, 'r14') || str_contains($text, 'h3_origin') || str_contains($text, 'h3_identity') || str_contains($text, 'parent_mismatch')) {
      return 'r10_r14_ownership';
    }
    if (str_contains($text, 'port') || str_contains($text, 'entrance') || str_contains($text, 'fully_covered')) {
      return 'ports';
    }
    if (str_contains($text, 'elevation')) {
      return 'elevation';
    }
    return 'rooms';
  }

  private function addCompileFailure(string $message, string $district_id, array &$blockers): void {
    $category = 'rooms';
    $code = 'district_compile_failed';
    if (str_starts_with($message, 'district_surface_port_invalid')
      || str_starts_with($message, 'district_surface_entrance_unresolved')
      || str_starts_with($message, 'district_surface_group_fully_covered')) {
      $category = 'ports';
      $code = str_starts_with($message, 'district_surface_port_invalid')
        ? 'district_compile_port_invalid'
        : (str_starts_with($message, 'district_surface_entrance_unresolved') ? 'district_compile_entrance_unresolved' : 'district_compile_group_fully_covered');
    }
    elseif (str_starts_with($message, 'district_surface_room_missing')) {
      $code = 'district_compile_room_missing';
    }
    elseif (str_starts_with($message, 'district_surface_placement_duplicate')) {
      $code = 'district_compile_placement_duplicate';
    }
    elseif (str_starts_with($message, 'district_surface_multiple_ground_placements')) {
      $code = 'district_compile_multiple_ground_placements';
    }
    elseif (str_starts_with($message, 'district_surface_ground_hex_count_invalid')) {
      $code = 'district_compile_ground_hex_count_invalid';
    }
    elseif (str_starts_with($message, 'district_surface_hex_invalid')) {
      $code = 'district_compile_hex_invalid';
    }
    elseif (str_starts_with($message, 'district_surface_entity_')) {
      $code = 'district_compile_entity_invalid';
    }
    elseif (str_starts_with($message, 'district_surface_h3_origin_missing')) {
      $category = 'r10_r14_ownership';
      $code = 'district_compile_h3_origin_missing';
    }
    elseif (str_starts_with($message, 'district_surface_h3_identity_invalid')) {
      $category = 'r10_r14_ownership';
      $code = 'district_compile_h3_identity_invalid';
    }
    elseif (str_starts_with($message, 'Native H3 district origin')) {
      $category = 'r10_r14_ownership';
      $code = 'district_compile_h3_origin_invalid';
    }
    elseif (str_starts_with($message, 'district_surface_requires_district')) {
      $category = 'r10_r14_ownership';
      $code = 'district_compile_requires_district';
    }
    elseif (str_starts_with($message, 'district_surface_district_id_blank')) {
      $category = 'r10_r14_ownership';
      $code = 'district_compile_district_id_missing';
    }
    elseif (str_starts_with($message, 'placement_transform_')) {
      if (str_contains($message, 'edge')) {
        $category = 'ports';
        $code = 'district_compile_port_invalid';
      }
      else {
        $code = 'district_compile_placement_invalid';
      }
    }

    $subjects = [$district_id];
    $parts = explode(':', $message, 2);
    if (isset($parts[1]) && $parts[1] !== '') {
      $subjects[] = $parts[1];
    }
    $blockers[] = $this->blocker('error', $code, $category, 'District compile rejected aggregate: ' . $message, $subjects, 'compile');
  }

  /**
   * Validates placement and room payload structure before compile.
   */
  private function checkRooms(array $dungeon, array $rooms, array &$blockers): void {
    $placements = $dungeon['room_placements'] ?? NULL;
    if (!is_array($placements)) {
      return;
    }
    $seen = [];
    $ground_count = 0;
    foreach ($placements as $index => $placement) {
      if (!is_array($placement)) {
        $blockers[] = $this->blocker('error', 'district_compile_placement_invalid', 'rooms', 'Room placement entry is not an object.', [(string) $index], 'rooms');
        continue;
      }
      $placement_id = is_string($placement['placement_id'] ?? NULL) ? $placement['placement_id'] : '';
      if ($placement_id === '' || trim($placement_id) === '') {
        $blockers[] = $this->blocker('error', 'district_compile_room_missing', 'rooms', 'Room placement is missing placement_id.', [(string) $index], 'rooms');
        continue;
      }
      if (isset($seen[$placement_id])) {
        $blockers[] = $this->blocker('error', 'district_compile_placement_duplicate', 'rooms', 'Duplicate room placement: ' . $placement_id, [$placement_id], 'rooms');
        continue;
      }
      $seen[$placement_id] = TRUE;

      $room = $rooms[$placement_id] ?? NULL;
      if (!is_array($room) || !is_array($room['hexes'] ?? NULL) || $room['hexes'] === []) {
        $blockers[] = $this->blocker('error', 'district_compile_room_missing', 'rooms', 'Room payload missing or has no hexes for placement: ' . $placement_id, [$placement_id], 'rooms');
        continue;
      }
      foreach ($room['hexes'] as $hex_index => $hex) {
        if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
          $blockers[] = $this->blocker('error', 'district_compile_hex_invalid', 'rooms', 'Room hex is missing integer q/r coordinates.', [$placement_id, (string) $hex_index], 'rooms');
        }
      }
      if (DistrictLevelTransition::isGroundPlacement($placement, $room)) {
        $ground_count++;
        $hex_count = is_array($room['hexes'] ?? NULL) ? count($room['hexes']) : 0;
        if (!in_array($hex_count, [2001, 2401], TRUE)) {
          $blockers[] = $this->blocker('error', 'district_compile_ground_hex_count_invalid', 'rooms', 'Ground placement must contain 2001 or 2401 hexes; got ' . $hex_count . '.', [$placement_id], 'rooms');
        }
      }

      $origin = $placement['origin'] ?? NULL;
      $rotation = $placement['rotation_steps'] ?? NULL;
      if (!is_array($origin) || !is_int($origin['q'] ?? NULL) || !is_int($origin['r'] ?? NULL)
        || !is_int($rotation) || $rotation < 0 || $rotation > 5) {
        $blockers[] = $this->blocker('error', 'district_compile_placement_invalid', 'rooms', 'Placement origin or rotation_steps is invalid.', [$placement_id], 'rooms');
      }
    }
    if ($ground_count > 1) {
      $blockers[] = $this->blocker('error', 'district_compile_multiple_ground_placements', 'rooms', 'Multiple ground placements are not allowed.', [], 'rooms');
    }
  }

  /**
   * Validates R10/R14 ownership of compiled surface hexes and groups.
   */
  private function checkOwnership(array $surface, array $dungeon, array &$blockers): void {
    $district_id = is_string($dungeon['dungeon_id'] ?? NULL) ? $dungeon['dungeon_id'] : '';
    $hexes = is_array($surface['hexes'] ?? NULL) ? $surface['hexes'] : [];
    if ($hexes === []) {
      $blockers[] = $this->blocker('error', 'district_compile_surface_empty', 'r10_r14_ownership', 'Compiled district surface contains no hexes.', [$district_id], 'ownership');
      return;
    }
    $seen_r14 = [];
    $parent = NULL;
    $owners = [];
    foreach ($hexes as $hex) {
      if (!is_array($hex)) {
        $blockers[] = $this->blocker('error', 'district_compile_hex_invalid', 'r10_r14_ownership', 'Compiled surface contains a non-array hex.', [$district_id], 'ownership');
        continue;
      }
      $r14 = $hex['h3_index_res14'] ?? NULL;
      if (!is_string($r14) || $r14 === '') {
        $blockers[] = $this->blocker('error', 'district_compile_r14_missing', 'r10_r14_ownership', 'Compiled surface hex is missing h3_index_res14.', [$district_id], 'ownership');
        continue;
      }
      if (isset($seen_r14[$r14])) {
        $blockers[] = $this->blocker('error', 'district_compile_r14_duplicate', 'r10_r14_ownership', 'Duplicate R14 H3 identity on compiled surface: ' . $r14, [$district_id, $r14], 'ownership');
        continue;
      }
      $seen_r14[$r14] = TRUE;
      try {
        $hex_parent = H3SpatialHelper::h3CellParent($r14, H3SpatialHelper::DISTRICT_RESOLUTION);
      }
      catch (\Throwable $exception) {
        $blockers[] = $this->blocker('error', 'district_compile_r14_invalid', 'r10_r14_ownership', 'Invalid R14 H3 identity ' . $r14 . ': ' . $exception->getMessage(), [$district_id, $r14], 'ownership');
        continue;
      }
      if ($parent === NULL) {
        $parent = $hex_parent;
      }
      elseif ($hex_parent !== $parent) {
        $blockers[] = $this->blocker('error', 'district_compile_r10_parent_mismatch', 'r10_r14_ownership', 'Compiled surface spans multiple R10 parents: ' . $parent . ' and ' . $hex_parent, [$district_id, $r14], 'ownership');
      }
      $group_id = is_string($hex['group_id'] ?? NULL) ? $hex['group_id'] : '';
      if ($group_id !== '') {
        $owners[$group_id][$this->hexKey($hex)] = TRUE;
      }
    }

    $groups = is_array($surface['groups'] ?? NULL) ? $surface['groups'] : [];
    $entrance_groups = [];
    foreach ($groups as $group) {
      if (!is_array($group)) {
        continue;
      }
      $group_id = is_string($group['group_id'] ?? NULL) ? $group['group_id'] : '';
      if (!empty($group['is_level_entrance'])) {
        $entrance_groups[] = $group_id;
      }
      if ($group_id === '' || !isset($owners[$group_id])) {
        $blockers[] = $this->blocker('error', 'district_compile_group_ownership_missing', 'r10_r14_ownership', 'Compiled group owns no surface hexes: ' . $group_id, [$district_id, $group_id], 'ownership');
        continue;
      }
      $entry_hex = $group['entry_hex'] ?? NULL;
      if (is_array($entry_hex) && is_int($entry_hex['q'] ?? NULL) && is_int($entry_hex['r'] ?? NULL)) {
        if (!isset($owners[$group_id][$entry_hex['q'] . ':' . $entry_hex['r']])) {
          $blockers[] = $this->blocker('error', 'district_compile_group_entry_unowned', 'ports', 'Group entry_hex is not owned by its group: ' . $group_id, [$district_id, $group_id], 'ownership');
        }
      }
    }
    if ($groups !== []) {
      if (count($entrance_groups) !== 1) {
        $blockers[] = $this->blocker('error', 'district_compile_entrance_unresolved', 'ports', 'Compiled surface must have exactly one entrance group.', [$district_id], 'ownership');
      }
      else {
        $entrance_id = (string) ($surface['entrance_group_id'] ?? '');
        if ($entrance_id === '' || $entrance_id !== $entrance_groups[0]) {
          $blockers[] = $this->blocker('error', 'district_compile_entrance_unresolved', 'ports', 'Compiled entrance_group_id does not match the entrance group.', [$district_id], 'ownership');
        }
      }
    }
  }

  /**
   * Validates compiled group and port summary consistency.
   */
  private function checkCompiledPorts(array $surface, array &$blockers): void {
    $entry_ports = is_array($surface['entry_ports'] ?? NULL) ? $surface['entry_ports'] : [];
    $seen = [];
    foreach ($entry_ports as $port) {
      if (!is_array($port)) {
        $blockers[] = $this->blocker('error', 'district_compile_port_invalid', 'ports', 'Compiled entry port is not an object.', [], 'ports');
        continue;
      }
      $port_id = is_string($port['port_id'] ?? NULL) ? $port['port_id'] : '';
      if ($port_id === '' || isset($seen[$port_id])) {
        $blockers[] = $this->blocker('error', 'district_compile_port_invalid', 'ports', 'Compiled entry port id is missing or duplicated: ' . $port_id, [$port_id], 'ports');
        continue;
      }
      $seen[$port_id] = TRUE;
      $hex = $port['hex'] ?? NULL;
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        $blockers[] = $this->blocker('error', 'district_compile_port_invalid', 'ports', 'Compiled entry port has invalid level hex: ' . $port_id, [$port_id], 'ports');
      }
    }
  }

  /**
   * Validates authored ports transform cleanly and are owned by their placement.
   */
  private function checkPorts(array $dungeon, array $rooms, ?array $surface, array &$blockers): void {
    $placements = $dungeon['room_placements'] ?? NULL;
    if (!is_array($placements)) {
      return;
    }
    $owners = [];
    if (is_array($surface)) {
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        if (is_array($hex) && is_string($hex['group_id'] ?? NULL) && $hex['group_id'] !== ''
          && is_int($hex['q'] ?? NULL) && is_int($hex['r'] ?? NULL)) {
          $owners[$hex['q'] . ':' . $hex['r']] = $hex['group_id'];
        }
      }
    }
    else {
      $owners = $this->expectedOwnerMap($dungeon, $rooms);
    }

    foreach ($placements as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = is_string($placement['placement_id'] ?? NULL) ? $placement['placement_id'] : '';
      $room = $rooms[$placement_id] ?? NULL;
      if ($placement_id === '' || !is_array($room)) {
        continue;
      }
      $ports = [];
      if (is_array($room['entry_ports'] ?? NULL)) {
        foreach ($room['entry_ports'] as $port) {
          $ports[] = ['kind' => 'entry', 'port' => $port];
        }
      }
      if (strtolower((string) ($room['room_type'] ?? '')) === 'street' && is_array($room['exit_ports'] ?? NULL)) {
        foreach ($room['exit_ports'] as $port) {
          $ports[] = ['kind' => 'exit', 'port' => $port];
        }
      }
      foreach ($ports as $item) {
        $port = $item['port'];
        $label = $item['kind'] . ':' . (is_array($port) && is_string($port['port_id'] ?? NULL) ? $port['port_id'] : '?');
        if (!is_array($port) || !is_array($port['hex'] ?? NULL)
          || !is_int($port['hex']['q'] ?? NULL) || !is_int($port['hex']['r'] ?? NULL)
          || !is_int($port['edge'] ?? NULL) || $port['edge'] < 0 || $port['edge'] > 5) {
          $blockers[] = $this->blocker('error', 'district_compile_port_invalid', 'ports', 'Port ' . $label . ' on ' . $placement_id . ' has invalid hex or edge.', [$placement_id, $label], 'ports');
          continue;
        }
        try {
          $level_port = RoomPlacementTransformer::toLevelPort($port['hex'], $port['edge'], $placement);
        }
        catch (\Throwable $exception) {
          $blockers[] = $this->blocker('error', 'district_compile_port_invalid', 'ports', 'Port ' . $label . ' on ' . $placement_id . ' failed transform: ' . $exception->getMessage(), [$placement_id, $label], 'ports');
          continue;
        }
        $key = $level_port['q'] . ':' . $level_port['r'];
        if (!isset($owners[$key]) || $owners[$key] !== $placement_id) {
          $blockers[] = $this->blocker('error', 'district_compile_port_unowned', 'ports', 'Port ' . $label . ' on ' . $placement_id . ' resolves outside its owned surface hex ' . $key . '.', [$placement_id, $label], 'ports');
        }
      }
    }
  }

  /**
   * Builds an ownership map matching compiler overlay ordering when compile fails.
   */
  private function expectedOwnerMap(array $dungeon, array $rooms): array {
    $entries = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $index => $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = is_string($placement['placement_id'] ?? NULL) ? $placement['placement_id'] : '';
      $room = $rooms[$placement_id] ?? NULL;
      if ($placement_id === '' || !is_array($room) || !is_array($room['hexes'] ?? NULL)) {
        continue;
      }
      $entries[] = [
        'index' => (int) $index,
        'placement' => $placement,
        'placement_id' => $placement_id,
        'room' => $room,
        'hex_count' => count($room['hexes']),
        'ground' => DistrictLevelTransition::isGroundPlacement($placement, $room),
      ];
    }
    usort($entries, static fn(array $a, array $b): int => $b['hex_count'] <=> $a['hex_count'] ?: $a['index'] <=> $b['index']);
    $has_ground = FALSE;
    foreach ($entries as $entry) {
      if ($entry['ground']) {
        $has_ground = TRUE;
        break;
      }
    }
    $owners = [];
    foreach ($entries as $entry) {
      if ($has_ground && !$entry['ground']) {
        continue;
      }
      foreach ((array) $entry['room']['hexes'] as $hex) {
        if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
          continue;
        }
        try {
          $level = RoomPlacementTransformer::toLevel($hex, $entry['placement']);
        }
        catch (\Throwable) {
          continue;
        }
        $owners[$level['q'] . ':' . $level['r']] = $entry['placement_id'];
      }
    }
    return $owners;
  }

  /**
   * Validates R14 elevations, override values, and effective merged elevation bounds.
   */
  private function checkElevations(array $dungeon, array $rooms, ?array $surface, array $options, array &$blockers): void {
    $r14 = [];
    if (array_key_exists('r14_elevations', $options)) {
      if (!is_array($options['r14_elevations'])) {
        $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'r14_elevations must be a map of hex keys to numeric elevations.', [], 'elevation');
      }
      else {
        foreach ($options['r14_elevations'] as $key => $value) {
          if (!$this->isValidNumericElevation($value)) {
            $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Invalid R14 elevation for ' . $key . '.', [(string) $key], 'elevation');
            continue;
          }
          $r14[(string) $key] = $value;
        }
      }
    }

    $base = [];
    $placed = [];
    $metadata = is_array($dungeon['metadata'] ?? NULL) ? $dungeon['metadata'] : [];
    $meta_overrides = $metadata['district_hex_overrides'] ?? NULL;
    if ($meta_overrides !== NULL && !is_array($meta_overrides)) {
      $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'metadata.district_hex_overrides must be an array.', [], 'elevation');
      $meta_overrides = NULL;
    }
    if (is_array($meta_overrides)) {
      foreach ($meta_overrides as $scope => $map) {
        if (!is_array($map)) {
          $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'District hex override map must be an array: ' . $scope, [(string) $scope], 'elevation');
          continue;
        }
        foreach ($map as $key => $entry) {
          if (!is_array($entry)) {
            continue;
          }
          if (array_key_exists('elevation_ft', $entry)) {
            if (!is_int($entry['elevation_ft']) || $entry['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN || $entry['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX) {
              $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'District hex override elevation_ft must be an integer within bounds at ' . $scope . '/' . $key . '.', [(string) $scope, (string) $key], 'elevation');
            }
            elseif ((string) $scope === '') {
              $base[(string) $key] = ['elevation_ft' => $entry['elevation_ft']];
            }
          }
        }
      }
    }

    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = is_string($placement['placement_id'] ?? NULL) ? $placement['placement_id'] : '';
      $room = $rooms[$placement_id] ?? NULL;
      if ($placement_id === '' || !is_array($room)) {
        continue;
      }
      $map = is_array($meta_overrides) && is_array($meta_overrides[$placement_id] ?? NULL) ? $meta_overrides[$placement_id] : [];
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
          continue;
        }
        $this->validateHexElevation($hex, $placement_id . ':' . $hex['q'] . ':' . $hex['r'], $blockers);
        $local_key = $hex['q'] . ':' . $hex['r'];
        $override = $map[$local_key] ?? NULL;
        if (!is_array($override) || !array_key_exists('elevation_ft', $override) || !is_int($override['elevation_ft'])) {
          continue;
        }
        if ($override['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN || $override['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX) {
          continue;
        }
        try {
          $level = RoomPlacementTransformer::toLevel($hex, $placement);
          $placed[$level['q'] . ':' . $level['r']] = ['elevation_ft' => $override['elevation_ft']];
        }
        catch (\Throwable) {
          continue;
        }
      }
    }

    foreach (['base_overrides' => &$base, 'placed_overrides' => &$placed] as $option_key => &$target) {
      if (!array_key_exists($option_key, $options)) {
        continue;
      }
      if (!is_array($options[$option_key])) {
        $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', $option_key . ' must be an array map.', [], 'elevation');
        continue;
      }
      foreach ($options[$option_key] as $key => $entry) {
        if (!is_array($entry) || !array_key_exists('elevation_ft', $entry)) {
          $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Invalid override entry in ' . $option_key . ' at ' . $key . '.', [(string) $key], 'elevation');
          continue;
        }
        $value = $entry['elevation_ft'];
        if (!is_int($value) || $value < DistrictTransitionRules::ELEVATION_MIN || $value > DistrictTransitionRules::ELEVATION_MAX) {
          $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Override elevation_ft must be an integer within bounds in ' . $option_key . ' at ' . $key . '.', [(string) $key], 'elevation');
          continue;
        }
        $target[(string) $key] = ['elevation_ft' => $value];
      }
    }
    unset($target);

    if (!is_array($surface) || !is_array($surface['hexes'] ?? NULL)) {
      return;
    }
    foreach ($surface['hexes'] as $hex) {
      if (is_array($hex)) {
        $this->validateHexElevation($hex, (string) ($hex['q'] ?? '?') . ':' . (string) ($hex['r'] ?? '?'), $blockers);
      }
    }
    $surface_elevations = [];
    foreach ($surface['hexes'] as $hex) {
      if (is_array($hex) && is_int($hex['elevation_ft'] ?? NULL)) {
        $surface_elevations[$this->hexKey($hex)] = $hex['elevation_ft'];
      }
    }
    $merged = DistrictSurfaceCompiler::mergeR14Elevation($surface['hexes'], $r14, $base, $placed);
    foreach ($merged as $hex) {
      if (!is_array($hex) || !is_int($hex['elevation_ft'] ?? NULL)
        || $hex['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN
        || $hex['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX) {
        $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Merged elevation is not an integer within bounds at ' . (string) ($hex['q'] ?? '?') . ':' . (string) ($hex['r'] ?? '?') . '.', [$this->hexKey($hex)], 'elevation');
        continue;
      }
      $key = $this->hexKey($hex);
      if (isset($surface_elevations[$key]) && $surface_elevations[$key] !== $hex['elevation_ft']) {
        $blockers[] = $this->blocker('error', 'district_compile_elevation_mismatch', 'elevation', 'Merged elevation ' . $hex['elevation_ft'] . ' differs from compiled surface elevation ' . $surface_elevations[$key] . ' at ' . $key . '.', [$key], 'elevation');
      }
    }
  }

  private function validateHexElevation(array $hex, string $subject, array &$blockers): void {
    if (!array_key_exists('elevation_ft', $hex)) {
      return;
    }
    if (!is_int($hex['elevation_ft'])
      || $hex['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN
      || $hex['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX) {
      $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Hex elevation_ft must be an integer within bounds at ' . $subject . '.', [$subject], 'elevation');
    }
  }

  private function isValidNumericElevation(mixed $value): bool {
    if (is_int($value)) {
      return TRUE;
    }
    if (is_float($value)) {
      return is_finite($value);
    }
    if (is_string($value) && is_numeric($value)) {
      return is_finite((float) $value);
    }
    return FALSE;
  }

  /**
   * Validates vertical transition markers against canonical stair rules.
   */
  private function checkVerticalTransitions(array $dungeon, array $rooms, array $options, array &$blockers): void {
    $rooms_by_version = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $version_id = is_string($placement['version_id'] ?? NULL) ? $placement['version_id'] : '';
      $placement_id = is_string($placement['placement_id'] ?? NULL) ? $placement['placement_id'] : '';
      if ($version_id !== '' && isset($rooms[$placement_id]) && is_array($rooms[$placement_id])) {
        $rooms_by_version[$version_id] = $rooms[$placement_id];
      }
    }
    try {
      $markers = DistrictLevelTransition::hexes($dungeon, static fn(string $version_id): ?array => $rooms_by_version[$version_id] ?? NULL);
    }
    catch (\InvalidArgumentException) {
      // Malformed or missing H3 origin is reported by ownership/compile checks.
      return;
    }
    if ($markers === []) {
      return;
    }

    $metadata_paths = [];
    $legacy_markers = [];
    foreach ($markers as $marker) {
      if (is_array($marker) && ($marker['source'] ?? NULL) === 'vertical_transition_metadata') {
        $transition_id = (string) ($marker['transition_id'] ?? '');
        if ($transition_id === '') {
          $h3 = (string) ($marker['h3_index_res14'] ?? '');
          $blockers[] = $this->blocker(
            'error',
            'district_compile_vertical_transition_invalid',
            'vertical_transitions',
            'Elevation transition marker is missing transition_id: ' . $h3,
            [$h3],
            'vertical_transitions',
          );
          continue;
        }
        $metadata_paths[$transition_id][] = $marker;
        continue;
      }
      $legacy_markers[] = $marker;
    }

    foreach ($metadata_paths as $transition_id => $path) {
      usort($path, static fn(array $a, array $b): int =>
        (int) ($a['transition_index'] ?? PHP_INT_MAX) <=> (int) ($b['transition_index'] ?? PHP_INT_MAX)
      );
      $length = (int) ($path[0]['path_length'] ?? 0);
      if ($length < 5 || $length > 20 || count($path) !== $length) {
        $blockers[] = $this->blocker(
          'error',
          'district_compile_vertical_transition_invalid',
          'vertical_transitions',
          'Elevation transition path must contain 5-20 unique cells and match its declared length: ' . $transition_id,
          [$transition_id],
          'vertical_transitions',
        );
        continue;
      }
      $upper = (int) ($path[0]['elevation_ft'] ?? 0) <= 0;
      $expected = DistrictTransitionRules::elevationProfileForLength($upper, $length);
      $transfer_h3 = (string) ($path[0]['transfer_h3'] ?? '');
      $seen = [];
      foreach ($path as $index => $marker) {
        $h3 = (string) ($marker['h3_index_res14'] ?? '');
        $actual_index = $marker['transition_index'] ?? NULL;
        if ($actual_index !== $index || isset($seen[$h3])) {
          $blockers[] = $this->blocker(
            'error',
            'district_compile_vertical_transition_invalid',
            'vertical_transitions',
            'Elevation transition path index or identity is invalid at ' . $h3 . '.',
            [$transition_id, $h3, 'index:' . (string) $actual_index],
            'vertical_transitions',
          );
        }
        $seen[$h3] = TRUE;
        if ((int) ($marker['path_length'] ?? 0) !== $length
          || (int) ($marker['elevation_ft'] ?? PHP_INT_MIN) !== $expected[$index]) {
          $blockers[] = $this->blocker(
            'error',
            'district_compile_elevation_mismatch',
            'elevation',
            'Elevation transition profile mismatch at ' . $h3 . '.',
            [$transition_id, $h3, 'expected_elevation_ft:' . $expected[$index]],
            'vertical_transitions',
          );
        }
        if ($index > 0) {
          $distance = RoomPortEdgePolicy::hexDistance(
            ['q' => (int) $path[$index - 1]['q'], 'r' => (int) $path[$index - 1]['r']],
            ['q' => (int) $marker['q'], 'r' => (int) $marker['r']],
          );
          if ($distance !== 1 || abs((int) $marker['elevation_ft'] - (int) $path[$index - 1]['elevation_ft']) > 5) {
            $blockers[] = $this->blocker(
              'error',
              'district_compile_vertical_transition_invalid',
              'vertical_transitions',
              'Elevation transition path must be contiguous and change at most 5 ft per H14 edge.',
              [$transition_id, (string) ($path[$index - 1]['h3_index_res14'] ?? ''), $h3],
              'vertical_transitions',
            );
          }
        }
      }
      if ((string) ($path[$length - 1]['h3_index_res14'] ?? '') !== $transfer_h3) {
        $blockers[] = $this->blocker(
          'error',
          'district_compile_vertical_transition_invalid',
          'vertical_transitions',
          'Elevation transition transfer_h3 must be the terminal path cell: ' . $transition_id,
          [$transition_id, $transfer_h3],
          'vertical_transitions',
        );
      }
    }

    foreach ($legacy_markers as $marker) {
      $h3 = is_array($marker) && is_string($marker['h3_index_res14'] ?? NULL) ? $marker['h3_index_res14'] : '';
      if (!is_array($marker)) {
        continue;
      }
      $source = (string) ($marker['source'] ?? 'terrain');
      if ($source !== 'terrain') {
        $blockers[] = $this->blocker('error', 'district_compile_vertical_transition_invalid', 'vertical_transitions', 'Vertical transition marker source must be terrain: ' . $source, [$h3], 'vertical_transitions');
      }
      $terrain = (string) ($marker['terrain_type'] ?? '');
      if ($terrain !== DistrictTransitionRules::TERRAIN) {
        $blockers[] = $this->blocker('error', 'district_compile_vertical_transition_invalid', 'vertical_transitions', 'Vertical transition terrain must be stairs: ' . $terrain, [$h3], 'vertical_transitions');
      }
      $elevation = $marker['elevation_ft'] ?? NULL;
      if (!is_int($elevation) || $elevation < DistrictTransitionRules::ELEVATION_MIN || $elevation > DistrictTransitionRules::ELEVATION_MAX) {
        $blockers[] = $this->blocker('error', 'district_compile_elevation_invalid', 'elevation', 'Vertical transition marker elevation_ft must be an integer within bounds: ' . $h3, [$h3], 'elevation');
      }
    }

    // A layer can carry one stair path per adjacent level (for example a
    // descent to the level below and an ascent to the level above), so
    // partition the markers into disjoint elevation-ordered paths. Elevations
    // may repeat across paths, never inside a single path.
    $paths = [];
    foreach (DistrictTransitionRules::orderByElevation($legacy_markers) as $marker) {
      $elevation = (int) ($marker['elevation_ft'] ?? 0);
      $placed = FALSE;
      foreach ($paths as $index => $path) {
        if ((int) ($path['last_elevation'] ?? PHP_INT_MIN) === $elevation) {
          continue;
        }
        if (count($path['markers']) < DistrictTransitionRules::MAX_PATH_LENGTH) {
          $paths[$index]['markers'][] = $marker;
          $paths[$index]['last_elevation'] = $elevation;
          $placed = TRUE;
          break;
        }
      }
      if (!$placed) {
        $paths[] = ['last_elevation' => $elevation, 'markers' => [$marker]];
      }
    }
    $explicit_upper = isset($options['upper']) ? (bool) $options['upper'] : NULL;
    foreach ($paths as $path) {
      $ordered = $path['markers'];
      $problem = DistrictTransitionRules::pathProblem($ordered);
      if ($problem !== NULL) {
        $blockers[] = $this->blocker(
          'error',
          'district_compile_vertical_transition_invalid',
          'vertical_transitions',
          'Vertical transition path invalid: ' . (is_array($problem) ? (string) ($problem['code'] ?? 'path_invalid') . ' - ' . (string) ($problem['message'] ?? '') : (string) $problem),
          array_map(static fn(array $marker): string => (string) ($marker['h3_index_res14'] ?? ''), $ordered),
          'vertical_transitions',
        );
        continue;
      }
      $upper = $explicit_upper ?? ((int) ($ordered[0]['elevation_ft'] ?? 0) <= 0);
      $expected_profile = DistrictTransitionRules::elevationProfileForLength($upper, count($ordered));
      foreach ($ordered as $index => $marker) {
        $expected = $expected_profile[$index];
        $actual = (int) ($marker['elevation_ft'] ?? 0);
        if ($actual !== $expected) {
          $h3 = (string) ($marker['h3_index_res14'] ?? '');
          $blockers[] = $this->blocker(
            'error',
            'district_compile_elevation_mismatch',
            'elevation',
            'Vertical transition elevation mismatch at path index ' . $index . ': expected ' . $expected . ', got ' . $actual . '.',
            [$h3, 'expected_elevation_ft:' . $expected, 'elevation_ft:' . $actual],
            'vertical_transitions',
          );
        }
      }
    }
  }

  /**
   * Validates that generated district ground has a passable entry/start cell.
   *
   * Same-level movement across R14 cells is ordinary H3 topology and chunk
   * scope loading, not a special traversal rule. Only vertical level
   * transitions (+/-1 with stairs or connectors) are special and they are
   * validated by checkVerticalTransitions(). A wall-only ground surface is
   * not a ready district.
   */
  private function checkTraversability(array $surface, array $dungeon, array &$blockers, bool $has_ground_placement = FALSE): void {
    $district_id = is_string($dungeon['dungeon_id'] ?? NULL) ? $dungeon['dungeon_id'] : '';
    if (!$has_ground_placement) {
      return;
    }
    $hexes_by_r14 = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !is_string($hex['h3_index_res14'] ?? NULL) || $hex['h3_index_res14'] === '') {
        continue;
      }
      $hexes_by_r14[$hex['h3_index_res14']] = $hex;
    }
    if ($hexes_by_r14 === []) {
      return;
    }
    $passable_r14 = [];
    foreach ($hexes_by_r14 as $r14 => $hex) {
      if ($this->terrainPassable($hex)) {
        $passable_r14[(string) $r14] = TRUE;
      }
    }
    if ($passable_r14 === []) {
      $blockers[] = $this->blocker('error', 'district_compile_ground_not_passable', 'traversability', 'District ground has no passable terrain.', [$district_id], 'traversability');
      return;
    }
    $entry_r14 = $this->districtEntryR14($surface, $hexes_by_r14);
    if ($entry_r14 === NULL) {
      $blockers[] = $this->blocker('error', 'district_compile_entry_not_passable', 'traversability', 'District surface has no resolvable entry/start hex.', [$district_id], 'traversability');
      return;
    }
    if (!isset($passable_r14[$entry_r14])) {
      $blockers[] = $this->blocker('error', 'district_compile_entry_not_passable', 'traversability', 'District entry/start hex is not passable.', [$district_id, $entry_r14], 'traversability');
      return;
    }
    // Same-level movement is ordinary R14 H3 neighbor traversal; all passable
    // ground must form one connected component holding the entry. No same-level
    // border-ingress path is required.
    $reachable = [$entry_r14 => TRUE];
    $queue = [$entry_r14];
    for ($i = 0; $i < count($queue); $i++) {
      try {
        $neighbors = H3SpatialHelper::h3GridDisk($queue[$i], 1);
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($neighbors as $neighbor) {
        $neighbor = strtolower((string) $neighbor);
        if (!isset($passable_r14[$neighbor]) || isset($reachable[$neighbor])) {
          continue;
        }
        $reachable[$neighbor] = TRUE;
        $queue[] = $neighbor;
      }
    }
    $unreachable = array_diff_key($passable_r14, $reachable);
    if ($unreachable !== []) {
      ksort($unreachable);
      $blockers[] = $this->blocker('error', 'district_compile_ground_disconnected', 'traversability', 'District passable ground is not one connected H3 component containing the entry/start hex.', [$district_id, $entry_r14, (string) array_key_first($unreachable)], 'traversability');
    }
  }

  /**
   * Returns whether a compiled surface hex is passable under verifier rules.
   */
  private function terrainPassable(array $hex): bool {
    $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
    if ($terrain === '') {
      return TRUE;
    }
    return !in_array($terrain, self::IMPASSABLE_TERRAINS, TRUE);
  }

  /**
   * Validates R10 boundary elevation continuity against the external ring.
   */
  private function checkBoundaryElevations(array $surface, array $options, array &$blockers, bool $has_ground_placement = FALSE): void {
    $neighbor_elevations = $options['neighbor_r14_elevations'] ?? NULL;
    if (!is_array($neighbor_elevations) || $neighbor_elevations === []) {
      return;
    }
    $neighbor_passable = $options['neighbor_r14_passable'] ?? NULL;
    $neighbor_locked = $options['neighbor_r14_locked'] ?? NULL;
    if (!is_array($neighbor_passable) || !is_array($neighbor_locked)) {
      throw new \RuntimeException('district_compile_boundary_canon_context_missing');
    }
    $hexes_by_r14 = [];
    $passable_r14 = [];
    $district_r10 = NULL;
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !is_string($hex['h3_index_res14'] ?? NULL) || $hex['h3_index_res14'] === '') {
        continue;
      }
      $r14 = $hex['h3_index_res14'];
      $hexes_by_r14[$r14] = $hex;
      if (self::hexIsPassable($hex)) {
        $passable_r14[$r14] = TRUE;
      }
      if ($district_r10 === NULL) {
        try {
          $district_r10 = H3SpatialHelper::h3CellParent($r14, H3SpatialHelper::DISTRICT_RESOLUTION);
        }
        catch (\Throwable) {
          continue;
        }
      }
    }
    if ($district_r10 === NULL || !$has_ground_placement || !$this->surfaceHasOpenGround($surface, $hexes_by_r14, $passable_r14)) {
      return;
    }

    ksort($hexes_by_r14, SORT_STRING);
    $stairs = $this->legalStairCells($surface, $hexes_by_r14);
    $reported = [];
    foreach ($hexes_by_r14 as $r14 => $hex) {
      if (!isset($passable_r14[$r14])) {
        continue;
      }
      try {
        $neighbors = H3SpatialHelper::h3GridDisk($r14, 1);
      }
      catch (\Throwable) {
        throw new \RuntimeException('district_compile_boundary_candidate_h3_invalid:' . $r14);
      }
      sort($neighbors, SORT_STRING);
      $district_elev = is_int($hex['elevation_ft'] ?? NULL) ? (int) $hex['elevation_ft'] : 0;
      foreach ($neighbors as $neighbor) {
        if (isset($hexes_by_r14[$neighbor])) {
          continue;
        }
        if (!array_key_exists($neighbor, $neighbor_elevations)) {
          continue;
        }
        if (!is_bool($neighbor_passable[$neighbor] ?? NULL)
          || !is_bool($neighbor_locked[$neighbor] ?? NULL)) {
          throw new \RuntimeException('district_compile_boundary_canon_context_invalid:' . $neighbor);
        }
        if (!$neighbor_passable[$neighbor]) {
          continue;
        }
        $neighbor_elev = $neighbor_elevations[$neighbor];
        if ((!is_int($neighbor_elev) && !is_float($neighbor_elev))
          || !is_finite((float) $neighbor_elev)
          || (float) (int) round((float) $neighbor_elev) !== (float) $neighbor_elev
          || $neighbor_elev < DistrictTransitionRules::ELEVATION_MIN
          || $neighbor_elev > DistrictTransitionRules::ELEVATION_MAX) {
          throw new \RuntimeException('district_compile_boundary_canon_elevation_invalid:' . $neighbor);
        }
        $delta = abs($district_elev - (int) round((float) $neighbor_elev));
        if ($delta <= 10) {
          continue;
        }
        if (isset($stairs[$r14]) || $neighbor_locked[$neighbor]) {
          continue;
        }
        if (isset($reported[$r14])) {
          continue;
        }
        $reported[$r14] = TRUE;
        $blockers[] = $this->blocker(
          'error',
          'district_compile_boundary_elevation_discontinuity',
          'boundary_elevation',
          'R10 boundary edge between ' . $r14 . ' (' . $district_elev . ' ft) and external cell ' . $neighbor . ' (' . (int) round((float) $neighbor_elev) . ' ft) has a ' . $delta . ' ft discontinuity without a legal transition.',
          [$district_r10, $r14, $neighbor, 'elevation_delta_ft:' . $delta],
          'boundary_elevation',
        );
      }
    }
  }

  /**
   * Indicates whether the dungeon has a district ground placement.
   */
  private function hasGroundPlacement(array $dungeon, array $rooms_by_placement): bool {
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $placement_id = is_array($placement) ? ($placement['placement_id'] ?? NULL) : NULL;
      $room_id = is_array($placement) ? ($placement['room_id'] ?? NULL) : NULL;
      $room = NULL;
      if (is_string($placement_id) && isset($rooms_by_placement[$placement_id]) && is_array($rooms_by_placement[$placement_id])) {
        $room = $rooms_by_placement[$placement_id];
      }
      elseif (is_string($room_id) && isset($rooms_by_placement[$room_id]) && is_array($rooms_by_placement[$room_id])) {
        $room = $rooms_by_placement[$room_id];
      }
      if (!is_array($room)) {
        continue;
      }
      try {
        if (DistrictLevelTransition::isGroundPlacement($placement, $room)) {
          return TRUE;
        }
      }
      catch (\Throwable) {
        continue;
      }
    }
    return FALSE;
  }

  /**
   * Returns whether a compiled surface hex is passable under movement rules.
   */
  public static function hexIsPassable(array $hex): bool {
    if (($hex['passable'] ?? NULL) === FALSE) {
      return FALSE;
    }
    $terrain = strtolower((string) ($hex['terrain_type'] ?? ''));
    if (in_array($terrain, self::IMPASSABLE_TERRAINS, TRUE)) {
      return FALSE;
    }
    foreach ((array) ($hex['objects'] ?? []) as $object) {
      if (is_array($object) && (($object['passable'] ?? TRUE) === FALSE || ($object['blocks_movement'] ?? FALSE) === TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Indicates whether the compiled surface carries generated/open ground data.
   */
  private function surfaceHasOpenGround(array $surface, array $hexes_by_r14, array $passable_r14): bool {
    foreach ($passable_r14 as $r14 => $_) {
      $terrain = strtolower((string) ($hexes_by_r14[$r14]['terrain_type'] ?? ''));
      if ($terrain !== '' && !in_array($terrain, self::IMPASSABLE_TERRAINS, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Resolves the district entry/start R14 cell from the entrance group or port.
   */
  private function districtEntryR14(array $surface, array $hexes_by_r14): ?string {
    $entrance_id = (string) ($surface['entrance_group_id'] ?? '');
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group) || (string) ($group['group_id'] ?? '') !== $entrance_id) {
        continue;
      }
      $entry = $group['entry_hex'] ?? NULL;
      if (is_array($entry) && is_int($entry['q'] ?? NULL) && is_int($entry['r'] ?? NULL)) {
        $r14 = $this->r14ForLevelHex($hexes_by_r14, (int) $entry['q'], (int) $entry['r']);
        if ($r14 !== NULL) {
          return $r14;
        }
      }
    }
    foreach ((array) ($surface['entry_ports'] ?? []) as $port) {
      if (!is_array($port) || empty($port['is_default'])) {
        continue;
      }
      $entry = $port['hex'] ?? NULL;
      if (is_array($entry) && is_int($entry['q'] ?? NULL) && is_int($entry['r'] ?? NULL)) {
        $r14 = $this->r14ForLevelHex($hexes_by_r14, (int) $entry['q'], (int) $entry['r']);
        if ($r14 !== NULL) {
          return $r14;
        }
      }
    }
    return NULL;
  }

  private function r14ForLevelHex(array $hexes_by_r14, int $q, int $r): ?string {
    foreach ($hexes_by_r14 as $r14 => $hex) {
      if (is_int($hex['q'] ?? NULL) && is_int($hex['r'] ?? NULL) && (int) $hex['q'] === $q && (int) $hex['r'] === $r) {
        return (string) $r14;
      }
    }
    return NULL;
  }

  /**
   * Returns stair cells that participate in a legal level transition path.
   *
   * @return array<string, bool>
   *   Map of R14 h3_index values belonging to a valid transition path.
   */
  private function legalStairCells(array $surface, array $hexes_by_r14): array {
    $stairs = [];
    foreach ($hexes_by_r14 as $r14 => $hex) {
      if (strtolower((string) ($hex['terrain_type'] ?? '')) === DistrictTransitionRules::TERRAIN) {
        $stairs[(string) $r14] = $hex;
      }
    }
    if ($stairs === []) {
      return [];
    }
    $ordered = DistrictTransitionRules::orderByElevation(array_values($stairs));
    if (DistrictTransitionRules::pathProblem($ordered) !== NULL) {
      return [];
    }
    $legal = [];
    foreach ($ordered as $hex) {
      if (is_string($hex['h3_index_res14'] ?? NULL)) {
        $legal[$hex['h3_index_res14']] = TRUE;
      }
    }
    return $legal;
  }

  private function compiledSurface(array $dungeon, array $rooms_by_placement, string $surface_id): ?array {
    try {
      return DistrictSurfaceCompiler::compile($dungeon, DistrictSurfaceCompiler::applyHexOverrides($dungeon, $rooms_by_placement), $surface_id);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  private function planSummary(array $plan_receipt): array {
    $evidence = is_array($plan_receipt['evidence'] ?? NULL) ? $plan_receipt['evidence'] : [];
    return [
      'schema_version' => $plan_receipt['schema_version'] ?? NULL,
      'basis' => $plan_receipt['basis'] ?? NULL,
      'mode' => $plan_receipt['mode'] ?? 'simulation',
      'draft_id' => $plan_receipt['draft_id'] ?? NULL,
      'seed' => $plan_receipt['seed'] ?? NULL,
      'profile' => $plan_receipt['profile'] ?? NULL,
      'base_revision' => $plan_receipt['base_revision'] ?? NULL,
      'expected_revision' => $plan_receipt['expected_revision'] ?? NULL,
      'projected_revision' => $plan_receipt['projected_revision'] ?? NULL,
      'result_revision' => $plan_receipt['result_revision'] ?? NULL,
      'command_count' => $plan_receipt['command_count'] ?? 0,
      'simulated_count' => $plan_receipt['simulated_count'] ?? 0,
      'applied_count' => 0,
      'room_versions' => $plan_receipt['room_versions'] ?? [],
      'placement_ids' => $plan_receipt['placement_ids'] ?? [],
      'placements' => $plan_receipt['placements'] ?? [],
      'plan_validated' => (bool) ($evidence['plan_validated'] ?? TRUE),
      'expected_revisions_respected' => (bool) ($evidence['expected_revisions_respected'] ?? TRUE),
      'simulation_preflight_passed' => (bool) ($evidence['simulation_preflight_passed'] ?? TRUE),
      'draft_mutated' => FALSE,
      'published' => FALSE,
    ];
  }

  private function summarizeValidation(mixed $validation): array {
    if (!is_array($validation)) {
      return ['is_valid' => NULL, 'findings' => []];
    }
    $findings = is_array($validation['findings'] ?? NULL) ? $validation['findings'] : [];
    return [
      'is_valid' => isset($validation['is_valid']) ? (bool) $validation['is_valid'] : NULL,
      'finding_count' => count($findings),
      'findings' => $findings,
    ];
  }

  private function surfaceSummary(?array $surface): ?array {
    if (!is_array($surface)) {
      return NULL;
    }
    $r14 = [];
    $parents = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $r14_id = is_string($hex['h3_index_res14'] ?? NULL) ? $hex['h3_index_res14'] : '';
      if ($r14_id !== '') {
        $r14[$r14_id] = TRUE;
        try {
          $parent = H3SpatialHelper::h3CellParent($r14_id, H3SpatialHelper::DISTRICT_RESOLUTION);
          $parents[$parent] = TRUE;
        }
        catch (\Throwable) {
          // Invalid identities are reported as blockers.
        }
      }
    }
    return [
      'surface_id' => $surface['surface_id'] ?? NULL,
      'hex_count' => count((array) ($surface['hexes'] ?? [])),
      'group_count' => count((array) ($surface['groups'] ?? [])),
      'entry_port_count' => count((array) ($surface['entry_ports'] ?? [])),
      'exit_port_count' => count((array) ($surface['exit_ports'] ?? [])),
      'entrance_group_id' => (string) ($surface['entrance_group_id'] ?? ''),
      'r14_hex_count' => count($r14),
      'r10_parent_count' => count($parents),
    ];
  }

  private function receipt(array $dungeon, string $surface_id, ?array $surface, array $blockers, array $warnings, array $editor_summary, array $evidence): array {
    $blockers = $this->dedupeFindings($blockers);
    $warnings = $this->dedupeFindings($warnings);
    usort($blockers, fn(array $a, array $b): int => array_search($a['category'], self::CATEGORIES, TRUE) <=> array_search($b['category'], self::CATEGORIES, TRUE)
      ?: $a['code'] <=> $b['code']
      ?: $a['message'] <=> $b['message']);
    usort($warnings, fn(array $a, array $b): int => $a['code'] <=> $b['code'] ?: $a['message'] <=> $b['message']);

    $checks = [];
    $by_category = [];
    foreach (self::CATEGORIES as $category) {
      $category_blockers = count(array_filter($blockers, static fn(array $blocker): bool => $blocker['category'] === $category));
      $category_warnings = count(array_filter($warnings, static fn(array $warning): bool => $warning['category'] === $category));
      $checks[$category] = [
        'passed' => $category_blockers === 0,
        'blocker_count' => $category_blockers,
        'warning_count' => $category_warnings,
      ];
      $by_category[$category] = $category_blockers;
    }

    $district_id = is_string($dungeon['dungeon_id'] ?? NULL) ? $dungeon['dungeon_id'] : '';
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'district_id' => $district_id,
      'surface_id' => $surface_id,
      'valid' => $blockers === [],
      'blockers' => $blockers,
      'warnings' => $warnings,
      'checks' => $checks,
      'counts' => [
        'blockers' => count($blockers),
        'warnings' => count($warnings),
        'by_category' => $by_category,
      ],
      'surface' => $this->surfaceSummary($surface),
      'editor_validation' => $editor_summary,
      'evidence' => [
        'published' => FALSE,
        'draft_mutated' => FALSE,
        'canonical_written' => FALSE,
        'h3_table_written' => FALSE,
        'validated_before_publish' => TRUE,
        'compile_attempted' => (bool) ($evidence['compile_attempted'] ?? FALSE),
        'simulation_only' => (bool) ($evidence['simulation_only'] ?? FALSE),
      ],
    ];
  }

  private function blocker(string $severity, string $code, string $category, string $message, array $subjects, string $source): array {
    return [
      'severity' => $severity,
      'code' => $code,
      'category' => $category,
      'message' => $message,
      'subjects' => array_values($subjects),
      'source' => $source,
    ];
  }

  private function dedupeFindings(array $findings): array {
    $seen = [];
    $result = [];
    foreach ($findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $key = ($finding['severity'] ?? '') . '|' . ($finding['category'] ?? '') . '|' . ($finding['code'] ?? '') . '|' . ($finding['message'] ?? '') . '|' . json_encode($finding['subjects'] ?? []);
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $result[] = $finding;
    }
    return $result;
  }

  private function hexKey(array $hex): string {
    return (string) ($hex['q'] ?? '?') . ':' . (string) ($hex['r'] ?? '?');
  }

}
