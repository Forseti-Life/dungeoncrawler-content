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
    $applicable = array_filter($checklist, static fn(array $item): bool => empty($item['deferred']));
    $checks_by_id = [];
    foreach ($checklist as $item) {
      $checks_by_id[$item['id']] = $item;
    }
    $last_stage = array_key_last($stages);
    $current_stage = $last_stage;
    $stage_rows = [];
    foreach ($stages as $number => $stage) {
      $done = self::completeChecks($stage['checks']);
      $total = count($stage['checks']);
      if ($current_stage === $last_stage && $number < $last_stage && $done !== $total) {
        $current_stage = $number;
      }
      $incomplete_checks = [];
      foreach ($stage['check_ids'] ?? [] as $check_id) {
        $check = $checks_by_id[$check_id] ?? NULL;
        if ($check === NULL || !empty($check['deferred']) || $check['complete']) {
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
    ];
  }

  public static function completeChecks(array $checks): int {
    return count(array_filter($checks, static fn(bool|float $check): bool => (float) $check === 1.0));
  }

  public static function stagePercent(array $checks): int {
    if ($checks === []) {
      return 100;
    }
    $percent = (int) round(100 * array_sum($checks) / count($checks));
    return self::completeChecks($checks) === count($checks) ? 100 : min(99, $percent);
  }

  public static function validationChecks(bool $valid, array $review): array {
    return isset($review['warning_review_fraction']) ? [$valid, $review['warning_review_fraction']] : [$valid];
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
