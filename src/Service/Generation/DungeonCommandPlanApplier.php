<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\DungeonEditorService;

/**
 * Applies canonical dungeon generation command plans to editor drafts.
 *
 * Expected revisions are checked by an editor simulation preflight against
 * the plan's base revision. The apply path sends every command in one atomic
 * DungeonEditorService::applyCommands() batch and returns a receipt of the
 * room versions and placement IDs. It never publishes.
 */
final class DungeonCommandPlanApplier {

  public const SCHEMA_VERSION = 'dungeon-command-plan-application-v1';
  public const BASIS = 'dungeon_command_plan_applier_v1';
  public const MODE_SIMULATION = 'simulation';
  public const MODE_APPLY = 'apply';

  private const PLAN_VERSION = 'editor-gm-command-plan-v1';
  private const MAX_COMMANDS = 120;
  private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  public function __construct(private readonly DungeonEditorService $editor) {}

  /**
   * Simulates a canonical dungeon plan without mutating the draft.
   *
   * @param array<string, mixed> $plan
   *   CanonicalDungeonLayoutPlanService::generateDungeonLayoutPlan() output.
   * @param string $profile
   *   Validation profile used by the editor simulation.
   *
   * @return array<string, mixed>
   *   Generation receipt for the simulated plan.
   */
  public function simulatePlan(array $plan, string $profile = 'editing'): array {
    $prepared = $this->preparePlan($plan);
    $simulation = $this->simulate($prepared, $profile);
    $placements = $this->resolvePlacements($prepared, $simulation);
    return $this->receipt(self::MODE_SIMULATION, $prepared, $profile, $simulation, NULL, $placements);
  }

  /**
   * Applies a canonical dungeon plan in one atomic command batch.
   *
   * @param array<string, mixed> $plan
   *   CanonicalDungeonLayoutPlanService::generateDungeonLayoutPlan() output.
   * @param string $profile
   *   Validation profile used by the preflight simulation.
   *
   * @return array<string, mixed>
   *   Generation receipt for the applied plan.
   */
  public function applyPlan(array $plan, string $profile = 'editing'): array {
    $prepared = $this->preparePlan($plan);
    $simulation = $this->simulate($prepared, $profile);
    $placements = $this->resolvePlacements($prepared, $simulation);

    // An atomic batch applies every command against the same base revision.
    $batch = $prepared['commands'];
    foreach ($batch as &$command) {
      $command['expected_revision'] = $prepared['base_revision'];
    }
    unset($command);

    $result = $this->editor->applyCommands($prepared['draft_id'], $batch);
    $this->assertApplyResult($prepared, $result, $placements);
    return $this->receipt(self::MODE_APPLY, $prepared, $profile, $simulation, $result, $placements);
  }

  /**
   * Validates plan structure and builds deterministic command envelopes.
   *
   * @return array<string, mixed>
   *   Prepared draft metadata, envelopes, and planned placements.
   */
  private function preparePlan(array $plan): array {
    $command_plan = $plan['command_plan'] ?? NULL;
    if (!is_array($command_plan) || ($command_plan['schema_version'] ?? NULL) !== self::PLAN_VERSION) {
      throw new \InvalidArgumentException('dungeon_command_plan_invalid');
    }
    $draft_id = $command_plan['draft_id'] ?? NULL;
    if (!is_string($draft_id) || !preg_match(self::UUID_PATTERN, $draft_id)) {
      throw new \InvalidArgumentException('dungeon_command_plan_draft_id_invalid');
    }
    $base_revision = $command_plan['base_revision'] ?? NULL;
    if (!is_int($base_revision) || $base_revision < 0) {
      throw new \InvalidArgumentException('dungeon_command_plan_revision_invalid');
    }
    $seed = $plan['seed'] ?? NULL;
    if (!is_int($seed) || $seed < 0) {
      throw new \InvalidArgumentException('dungeon_command_plan_seed_invalid');
    }
    $steps = $command_plan['steps'] ?? NULL;
    if (!is_array($steps) || !array_is_list($steps) || $steps === [] || count($steps) > self::MAX_COMMANDS) {
      throw new \InvalidArgumentException('dungeon_command_plan_steps_invalid');
    }

    $normalized = [];
    $placements = [];
    foreach ($steps as $index => $step) {
      if (!is_array($step)
        || !is_string($step['command_type'] ?? NULL)
        || trim($step['command_type']) === ''
        || !is_array($step['payload'] ?? NULL)) {
        throw new \InvalidArgumentException('dungeon_command_plan_step_invalid:' . $index);
      }
      $normalized[] = [
        'step' => is_int($step['step'] ?? NULL) ? $step['step'] : $index + 1,
        'command_type' => $step['command_type'],
        'payload' => $step['payload'],
      ];
      if ($step['command_type'] === 'place_room') {
        $payload = $step['payload'];
        if (!is_string($payload['room_id'] ?? NULL) || $payload['room_id'] === ''
          || !is_string($payload['version_id'] ?? NULL) || $payload['version_id'] === '') {
          throw new \InvalidArgumentException('dungeon_command_plan_step_invalid:' . $index);
        }
        $placement_id = $payload['placement_id'] ?? NULL;
        if ($placement_id !== NULL && (!is_string($placement_id) || !preg_match(self::UUID_PATTERN, $placement_id))) {
          throw new \InvalidArgumentException('dungeon_command_plan_step_invalid:' . $index);
        }
        $placements[] = [
          'command_index' => $index,
          'step' => $normalized[array_key_last($normalized)]['step'],
          'placement_id' => $placement_id,
          'room_id' => $payload['room_id'],
          'version_id' => $payload['version_id'],
        ];
      }
    }

    return [
      'draft_id' => $draft_id,
      'base_revision' => $base_revision,
      'seed' => $seed,
      'commands' => $this->envelopes($normalized, $base_revision, $seed, $draft_id),
      'placements' => $placements,
      'room_versions' => $this->roomVersions($plan, $placements),
    ];
  }

  /**
   * Builds command envelopes matching canonical plan simulation semantics.
   */
  private function envelopes(array $steps, int $base_revision, int $seed, string $draft_id): array {
    $envelopes = [];
    foreach ($steps as $index => $step) {
      $envelopes[] = [
        'command_id' => $this->deterministicUuid($seed, 'dungeon-command:' . $draft_id, $index + 1),
        'expected_revision' => $base_revision + $index,
        'type' => $step['command_type'],
        'payload' => $step['payload'],
        'issued_at' => gmdate(DATE_RFC3339),
      ];
    }
    return $envelopes;
  }

  /**
   * Runs the editor simulation preflight and enforces expected revisions.
   */
  private function simulate(array $prepared, string $profile): array {
    $simulation = $this->editor->simulateCommands($prepared['draft_id'], $prepared['commands'], $profile);
    if (!is_array($simulation)) {
      throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
    }
    if (($simulation['draft_id'] ?? NULL) !== $prepared['draft_id']) {
      throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
    }
    if (($simulation['base_revision'] ?? NULL) !== $prepared['base_revision']) {
      throw new \RuntimeException('revision_conflict');
    }
    $rejected = $simulation['rejected'] ?? NULL;
    if ($rejected !== NULL) {
      $code = is_array($rejected) ? (string) ($rejected['code'] ?? 'command_rejected') : 'command_rejected';
      throw new \DomainException('dungeon_command_plan_rejected:' . $code);
    }
    $commands = $prepared['commands'];
    $applied = $simulation['applied'] ?? NULL;
    if (!is_array($applied) || !array_is_list($applied) || count($applied) !== count($commands)
      || ($simulation['projected_revision'] ?? NULL) !== $prepared['base_revision'] + count($commands)) {
      throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
    }
    foreach ($commands as $index => $command) {
      $entry = $applied[$index] ?? NULL;
      if (!is_array($entry)
        || ($entry['command_id'] ?? NULL) !== $command['command_id']
        || ($entry['type'] ?? NULL) !== $command['type']
        || ($entry['result_revision'] ?? NULL) !== $prepared['base_revision'] + $index + 1) {
        throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
      }
    }
    return $simulation;
  }

  /**
   * Resolves planned placement IDs from the simulation projection.
   */
  private function resolvePlacements(array $prepared, array $simulation): array {
    $applied = $simulation['applied'];
    $placements = [];
    foreach ($prepared['placements'] as $planned) {
      $index = $planned['command_index'];
      $outcome = $applied[$index];
      $applied_id = $outcome['placement_id'] ?? NULL;
      if ($planned['placement_id'] === NULL) {
        if (!is_string($applied_id) || !preg_match(self::UUID_PATTERN, $applied_id)) {
          throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
        }
        $placement_id = $applied_id;
      }
      elseif (!is_string($applied_id) || $applied_id !== $planned['placement_id']) {
        throw new \RuntimeException('dungeon_command_plan_simulation_mismatch');
      }
      else {
        $placement_id = $planned['placement_id'];
      }
      $placements[] = [
        'placement_id' => $placement_id,
        'room_id' => $planned['room_id'],
        'version_id' => $planned['version_id'],
        'step' => $planned['step'],
        'command_id' => $prepared['commands'][$index]['command_id'],
        'expected_revision' => $prepared['base_revision'] + $index,
        'projected_revision' => $outcome['result_revision'],
      ];
    }
    return $placements;
  }

  /**
   * Verifies the applied batch advanced exactly one revision with all placements.
   */
  private function assertApplyResult(array $prepared, array $result, array $placements): void {
    if (($result['applied_count'] ?? NULL) !== count($prepared['commands'])) {
      throw new \RuntimeException('dungeon_command_plan_apply_mismatch');
    }
    $expected_revision = $prepared['base_revision'] + 1;
    if (($result['result_revision'] ?? NULL) !== $expected_revision) {
      throw new \RuntimeException('revision_conflict');
    }
    $draft = $result['draft'] ?? NULL;
    if (!is_array($draft) || ($draft['revision'] ?? NULL) !== $expected_revision) {
      throw new \RuntimeException('dungeon_command_plan_apply_mismatch');
    }
    if (isset($draft['draft_id']) && $draft['draft_id'] !== $prepared['draft_id']) {
      throw new \RuntimeException('dungeon_command_plan_apply_mismatch');
    }
    $actual = [];
    foreach ((array) ($draft['dungeon']['room_placements'] ?? []) as $placement) {
      if (is_array($placement) && is_string($placement['placement_id'] ?? NULL)) {
        $actual[$placement['placement_id']] = $placement;
      }
    }
    foreach ($placements as $placement) {
      $id = $placement['placement_id'];
      if (!isset($actual[$id])
        || ($actual[$id]['room_id'] ?? NULL) !== $placement['room_id']
        || ($actual[$id]['version_id'] ?? NULL) !== $placement['version_id']) {
        throw new \RuntimeException('dungeon_command_plan_apply_mismatch');
      }
    }
  }

  /**
   * Builds room-version receipt entries from selected rooms or place steps.
   */
  private function roomVersions(array $plan, array $placements): array {
    if (array_key_exists('selected_rooms', $plan)) {
      $selected = $plan['selected_rooms'];
      if (!is_array($selected) || !array_is_list($selected)) {
        throw new \InvalidArgumentException('dungeon_command_plan_rooms_invalid');
      }
      $versions = [];
      foreach ($selected as $index => $room) {
        if (!is_array($room)
          || !is_string($room['room_id'] ?? NULL) || $room['room_id'] === ''
          || !is_string($room['version_id'] ?? NULL) || $room['version_id'] === '') {
          throw new \InvalidArgumentException('dungeon_command_plan_room_invalid:' . $index);
        }
        $versions[] = [
          'room_id' => $room['room_id'],
          'version_id' => $room['version_id'],
          'version' => $room['version'] ?? NULL,
          'role' => $room['role'] ?? NULL,
        ];
      }
      return $versions;
    }

    $versions = [];
    foreach ($placements as $placement) {
      $key = $placement['room_id'] . ':' . $placement['version_id'];
      $versions[$key] = [
        'room_id' => $placement['room_id'],
        'version_id' => $placement['version_id'],
        'version' => NULL,
        'role' => NULL,
      ];
    }
    return array_values($versions);
  }

  /**
   * Returns the generation receipt for a simulated or applied plan.
   */
  private function receipt(string $mode, array $prepared, string $profile, array $simulation, ?array $result, array $placements): array {
    $applied = $result !== NULL;
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'mode' => $mode,
      'draft_id' => $prepared['draft_id'],
      'seed' => $prepared['seed'],
      'profile' => $profile,
      'base_revision' => $prepared['base_revision'],
      'expected_revision' => $prepared['base_revision'],
      'projected_revision' => $simulation['projected_revision'],
      'result_revision' => $applied ? (int) $result['result_revision'] : $prepared['base_revision'],
      'command_count' => count($prepared['commands']),
      'simulated_count' => count($simulation['applied']),
      'applied_count' => $applied ? (int) $result['applied_count'] : 0,
      'room_versions' => $prepared['room_versions'],
      'placement_ids' => array_column($placements, 'placement_id'),
      'placements' => $placements,
      'command_results' => $simulation['applied'],
      'validation' => $simulation['validation'] ?? [],
      'evidence' => [
        'plan_validated' => TRUE,
        'expected_revisions_respected' => TRUE,
        'command_batch_atomic' => $applied,
        'simulation_preflight_passed' => TRUE,
        'draft_mutated' => $applied,
        'published' => FALSE,
      ],
    ];
  }

  /**
   * Deterministic UUID matching CanonicalDungeonLayoutPlanService::envelopesFromSteps().
   */
  private function deterministicUuid(int $seed, string $scope, int $index): string {
    $hex = substr(hash('sha256', $seed . ':' . $scope . ':' . $index), 0, 32);
    $hex[12] = '4';
    $variant = hexdec($hex[16]);
    $hex[16] = dechex(($variant & 0x3) | 0x8);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
  }

}
