<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

/**
 * Builds the draft status projection shared by the Dungeon and Room editors.
 *
 * Same shape as StorylineAuthoringDraftService::summarizeDraftState(). Each
 * editor supplies its own checklist and stage checks, computed from the saved
 * draft and its validation; this only derives the totals from them.
 */
final class EditorDraftStatusProjection {

  public const CHECK_STATES = ['pass', 'fail', 'warn', 'na'];

  /**
   * Builds one canonical validation check row.
   *
   * @param array<string, mixed> $options
   *   Optional keys: object_type, object_id, detail, blocks_publish,
   *   counts_toward_completion, source, evidence, finding_code, route,
   *   resolution.
   *
   * @return array<string, mixed>
   *   Canonical validation check metadata.
   */
  public static function check(
    string $check_id,
    string $check_type,
    string $label,
    string $state,
    array $options = [],
  ): array {
    if ($check_id === '' || $check_type === '' || $label === '' || !in_array($state, self::CHECK_STATES, TRUE)) {
      throw new \InvalidArgumentException('validation_check_invalid:' . $check_id . ':' . $state);
    }
    $resolution = $options['resolution'] ?? NULL;
    if ($resolution !== NULL && !in_array($resolution, ['creative', 'automated', 'editorial'], TRUE)) {
      throw new \InvalidArgumentException('validation_check_resolution_invalid:' . $check_id);
    }
    $applicable = $state !== 'na';
    $counts = array_key_exists('counts_toward_completion', $options)
      ? (bool) $options['counts_toward_completion']
      : $applicable;
    $blocks_publish = (bool) ($options['blocks_publish'] ?? FALSE);
    if ($blocks_publish && $state !== 'fail') {
      throw new \InvalidArgumentException('validation_check_publish_block_invalid:' . $check_id . ':' . $state);
    }
    return [
      'check_id' => $check_id,
      'object_type' => (string) ($options['object_type'] ?? ''),
      'object_id' => (string) ($options['object_id'] ?? ''),
      'check_type' => $check_type,
      'label' => $label,
      'detail' => (string) ($options['detail'] ?? ''),
      'state' => $state,
      'applicable' => $applicable,
      'blocks_publish' => $blocks_publish,
      'counts_toward_completion' => $counts,
      'source' => (string) ($options['source'] ?? ''),
      'evidence' => $options['evidence'] ?? NULL,
      'finding_code' => isset($options['finding_code']) ? (string) $options['finding_code'] : NULL,
      'route' => isset($options['route']) ? (string) $options['route'] : NULL,
      'resolution' => $resolution,
    ];
  }

  /**
   * Builds the canonical validation check list for one object.
   *
   * @param array<int, array<string, mixed>> $checks
   *   Canonical checks or shorthand rows with check_id/check_type/label/state.
   *
   * @return array<int, array<string, mixed>>
   *   Canonical check rows.
   */
  public static function checks(array $checks): array {
    $normalized = [];
    $seen = [];
    foreach ($checks as $check) {
      $row = self::check(
        (string) ($check['check_id'] ?? ''),
        (string) ($check['check_type'] ?? ''),
        (string) ($check['label'] ?? ''),
        (string) ($check['state'] ?? ''),
        $check,
      );
      if (isset($seen[$row['check_id']])) {
        throw new \InvalidArgumentException('validation_check_duplicate:' . $row['check_id']);
      }
      $seen[$row['check_id']] = TRUE;
      $normalized[] = $row;
    }
    return $normalized;
  }

  /**
   * Percent from canonical validation checks with N/A excluded.
   *
   * @param array<int, array<string, mixed>> $checks
   *   Canonical check rows.
   */
  public static function checkPercent(array $checks): int {
    $counted = 0;
    $passed = 0;
    $all_passed = TRUE;
    foreach (self::checks($checks) as $check) {
      if (!$check['counts_toward_completion']) {
        continue;
      }
      $counted++;
      if ($check['state'] === 'pass') {
        $passed++;
      }
      else {
        $all_passed = FALSE;
      }
    }
    if ($counted === 0) {
      return 100;
    }
    $percent = (int) round(100 * $passed / $counted);
    return $all_passed ? 100 : min(99, $percent);
  }

  /**
   * Summary counts for a canonical validation check list.
   *
   * @return array{completed: int, total: int, applicable: int, na: int}
   */
  public static function checkCounts(array $checks): array {
    $counts = ['completed' => 0, 'total' => 0, 'applicable' => 0, 'na' => 0];
    foreach (self::checks($checks) as $check) {
      if (!$check['counts_toward_completion']) {
        $counts['na']++;
        continue;
      }
      $counts['total']++;
      $counts['applicable']++;
      if ($check['state'] === 'pass') {
        $counts['completed']++;
      }
    }
    return $counts;
  }

  /**
   * @param array $draft
   *   The saved draft: draft_id, revision, status.
   * @param array $validation
   *   Validation in the editor result shape: profile, is_valid, counts.
   * @param array<int, array{id: string, label: string, complete: bool, group: string, detail: string, field?: string}> $checklist
   *   Items in group minimum_content feed missing_content. field optionally names
   *   the editor metadata input that resolves an incomplete check.
   * @param array<int, array{label: string, checks: array<bool|float>, check_ids?: array<string>, metrics: array}> $stages
   *   Keyed by stage number from 1; the last stage is publication. check_ids
   *   lists the checklist items actionable under that stage.
   */
  public static function project(string $schema_version, array $draft, array $validation, array $checklist, array $stages, array $counts): array {
    $normalized_checklist = [];
    $checks_by_id = [];
    foreach ($checklist as $item) {
      $state = isset($item['state']) ? (string) $item['state'] : (empty($item['deferred']) ? (!empty($item['complete']) ? 'pass' : 'fail') : 'na');
      if (!in_array($state, self::CHECK_STATES, TRUE)) {
        throw new \InvalidArgumentException('validation_check_state_invalid:' . (string) ($item['id'] ?? ''));
      }
      $counts_toward_completion = array_key_exists('counts_toward_completion', $item)
        ? (bool) $item['counts_toward_completion']
        : $state !== 'na';
      $item['state'] = $state;
      $item['applicable'] = $state !== 'na';
      $item['complete'] = $state === 'pass';
      $item['counts_toward_completion'] = $state === 'na' ? FALSE : $counts_toward_completion;
      $normalized_checklist[] = $item;
      $checks_by_id[$item['id']] = $item;
    }
    $checklist = $normalized_checklist;
    $applicable = array_filter($checklist, static fn(array $item): bool => $item['counts_toward_completion']);
    $last_stage = array_key_last($stages);
    $current_stage = $last_stage;
    $stage_rows = [];
    foreach ($stages as $number => $stage) {
      $done = self::completeChecks($stage['checks']);
      $total = self::checkCount($stage['checks']);
      if ($current_stage === $last_stage && $number < $last_stage && $done !== $total) {
        $current_stage = $number;
      }
      $incomplete_checks = [];
      foreach ($stage['check_ids'] ?? [] as $check_id) {
        $check = $checks_by_id[$check_id] ?? NULL;
        if ($check === NULL || !empty($check['deferred']) || !$check['counts_toward_completion'] || $check['complete']) {
          continue;
        }
        $row = [
          'id' => $check['id'],
          'label' => $check['label'],
          'detail' => $check['detail'],
        ];
        if (!empty($check['field'])) {
          $row['field'] = (string) $check['field'];
        }
        $incomplete_checks[] = $row;
      }
      $stage_rows[] = [
        'stage' => $number,
        'label' => $stage['label'],
        'completion_percent' => self::stagePercent($stage['checks']),
        'complete' => $done === $total,
        'complete_checks' => $done,
        'total_checks' => $total,
        'incomplete_checks' => $incomplete_checks,
        'metrics' => $stage['metrics'],
      ];
    }

    return [
      'schema_version' => $schema_version,
      'draft_id' => (string) $draft['draft_id'],
      'revision' => (int) $draft['revision'],
      'status' => (string) $draft['status'],
      'validation_profile' => (string) $validation['profile'],
      'completion_percent' => self::authoringCompletionPercent($stage_rows, $last_stage),
      'object_publication_attestation' => self::publicationAttestation($draft),
      'completed_checks' => count(array_filter($applicable, static fn(array $item): bool => $item['complete'])),
      'total_checks' => count($applicable),
      'deferred_checks' => count($checklist) - count($applicable),
      'canonical_valid' => $validation['is_valid'],
      'error_count' => $validation['counts']['error'],
      'warning_count' => $validation['counts']['warning'],
      'current_stage' => $current_stage,
      'counts' => $counts,
      'stages' => $stage_rows,
      'missing_content' => array_values(array_map(
        static fn(array $item): string => $item['label'],
        array_filter($applicable, static fn(array $item): bool => $item['group'] === 'minimum_content' && !$item['complete']),
      )),
      'checklist' => $checklist,
      'validation_checks' => array_values(array_map(
        static fn(array $item): array => [
          'check_id' => (string) $item['id'],
          'object_type' => 'draft',
          'object_id' => (string) $draft['draft_id'],
          'check_type' => (string) ($item['check_type'] ?? $item['id']),
          'label' => (string) $item['label'],
          'detail' => (string) ($item['detail'] ?? ''),
          'state' => (string) $item['state'],
          'applicable' => (bool) $item['applicable'],
          'blocks_publish' => (bool) ($item['blocks_publish'] ?? FALSE),
          'counts_toward_completion' => (bool) $item['counts_toward_completion'],
          'source' => (string) ($item['source'] ?? ''),
          'evidence' => $item['evidence'] ?? NULL,
          'finding_code' => isset($item['finding_code']) ? (string) $item['finding_code'] : NULL,
          'route' => isset($item['route']) ? (string) $item['route'] : NULL,
          'resolution' => $item['resolution'] ?? NULL,
        ],
        $checklist,
      )),
    ];
  }

  /**
   * Counts checks that count toward completion, excluding N/A rows.
   */
  public static function checkCount(array $checks): int {
    $count = 0;
    foreach ($checks as $check) {
      if (is_array($check)) {
        $state = $check['state'] ?? NULL;
        if (in_array($state, self::CHECK_STATES, TRUE)) {
          if ($state !== 'na' && ($check['counts_toward_completion'] ?? TRUE)) {
            $count++;
          }
          continue;
        }
        throw new \InvalidArgumentException('validation_check_state_invalid');
      }
      $count++;
    }
    return $count;
  }

  public static function completeChecks(array $checks): int {
    $completed = 0;
    foreach ($checks as $check) {
      if (is_array($check)) {
        $state = $check['state'] ?? NULL;
        if (!in_array($state, self::CHECK_STATES, TRUE)) {
          throw new \InvalidArgumentException('validation_check_state_invalid');
        }
        if ($state === 'pass' && ($check['counts_toward_completion'] ?? TRUE)) {
          $completed++;
        }
        continue;
      }
      if ((float) $check === 1.0) {
        $completed++;
      }
    }
    return $completed;
  }

  public static function stagePercent(array $checks): int {
    $total = self::checkCount($checks);
    if ($total === 0) {
      return 100;
    }
    $sum = 0.0;
    foreach ($checks as $check) {
      if (is_array($check)) {
        $state = (string) $check['state'];
        if ($state === 'na' || !($check['counts_toward_completion'] ?? TRUE)) {
          continue;
        }
        $sum += $state === 'pass' ? 1.0 : 0.0;
        continue;
      }
      $sum += (float) $check;
    }
    $percent = (int) round(100 * $sum / $total);
    return self::completeChecks($checks) === $total ? 100 : min(99, $percent);
  }

  public static function validationChecks(bool $valid, array $review): array {
    return isset($review['warning_review_fraction']) ? [$valid, $review['warning_review_fraction']] : [$valid];
  }

  /**
   * Binary attestation for the object represented by one draft.
   */
  public static function publicationAttestation(array $draft): string {
    $status = trim((string) ($draft['status'] ?? ''));
    $published_version_id = trim((string) (
      $draft['published_version_id']
      ?? $draft['published_template_id']
      ?? ''
    ));
    if ($status === 'published' && $published_version_id !== '') {
      return 'published';
    }
    if ($draft !== [] && in_array($status, ['editing', 'active', 'draft', 'unpublished'], TRUE)) {
      return 'draft_changes_pending';
    }
    return 'not_available';
  }

  public static function authoringCompletionPercent(array $stage_rows, int $publication_stage): int {
    $authoring_percentages = array_values(array_map(
      static fn(array $stage): int => (int) $stage['completion_percent'],
      array_filter(
        $stage_rows,
        static fn(array $stage): bool => (int) $stage['stage'] !== $publication_stage,
      ),
    ));
    if ($authoring_percentages === []) {
      throw new \LogicException('authoring_stages_missing');
    }
    return self::averageCompletionPercent($authoring_percentages);
  }

  /**
   * Totals eight fixed 100-point tabs as one 800-point authoring score.
   */
  public static function eightStageCompletionPercent(array $stage_rows): int {
    $by_stage = [];
    foreach ($stage_rows as $stage) {
      if (!is_array($stage)) {
        throw new \InvalidArgumentException('storyline_stage_row_invalid');
      }
      $number = (int) ($stage['stage'] ?? 0);
      if ($number < 1 || $number > 8 || isset($by_stage[$number])) {
        throw new \InvalidArgumentException('storyline_stage_row_invalid');
      }
      $percent = (int) ($stage['completion_percent'] ?? -1);
      if ($percent < 0 || $percent > 100) {
        throw new \InvalidArgumentException('storyline_stage_percent_invalid');
      }
      $by_stage[$number] = $percent;
    }
    if (array_keys($by_stage) !== range(1, 8)) {
      throw new \InvalidArgumentException('storyline_stages_missing');
    }
    $total = array_sum($by_stage);
    $percent = (int) round($total / 800 * 100);
    return $total === 800 ? 100 : min(99, $percent);
  }

  /**
   * Never round an incomplete component up to 100%.
   *
   * @param array<int, int> $percentages
   *   Nonempty completion percentages between zero and one hundred.
   */
  public static function averageCompletionPercent(array $percentages): int {
    if ($percentages === [] || count(array_filter(
      $percentages,
      static fn(mixed $value): bool => is_int($value) && $value >= 0 && $value <= 100,
    )) !== count($percentages)) {
      throw new \InvalidArgumentException('completion_percentages_invalid');
    }
    $average = (int) round(array_sum($percentages) / count($percentages));
    return min($average, min($percentages) === 100 ? 100 : 99);
  }

  public static function cappedByChildCompletion(int $completion, int $child_completion): int {
    return min(max(0, $completion), max(0, min(100, $child_completion)));
  }

}
