<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

/**
 * Formats generation projections as concise editor-facing explanations.
 */
final class DistrictGenerationToolMessage {

  public static function readiness(array $readiness): string {
    $status = match ($readiness['status'] ?? NULL) {
      'ready' => 'ready to proceed',
      'pending' => 'still in progress',
      'failed' => 'blocked by a failed job or inconsistent job record',
      default => 'not yet determined',
    };
    $parts = [sprintf('District generation is %s.', $status)];
    $parts[] = self::job('District job', (array) ($readiness['district_job'] ?? []));
    $parts[] = self::job('Elevation job', (array) ($readiness['elevation_job'] ?? []));

    $blockers = array_values(array_filter(array_map(
      static fn(mixed $blocker): string => self::blocker((string) $blocker),
      (array) ($readiness['blockers'] ?? []),
    )));
    if ($blockers !== []) {
      $parts[] = 'What is holding it up: ' . implode('; ', $blockers) . '.';
    }
    if (($readiness['next_action'] ?? NULL) === 'inspect_ledger_integrity') {
      $parts[] = 'The job record needs an integrity check before retrying.';
    }

    return implode(' ', $parts);
  }

  public static function preview(array $preview): string {
    $district_id = trim((string) ($preview['district_id'] ?? ''));
    $profile_id = trim((string) ($preview['profile_id'] ?? ''));
    $readiness = (array) ($preview['readiness'] ?? []);
    $state = match ($readiness['status'] ?? NULL) {
      'ready' => 'ready to proceed',
      'pending' => 'waiting for prerequisites',
      'failed' => 'blocked',
      default => 'not ready',
    };
    $description = 'Preview only';
    if ($district_id !== '') {
      $description .= ' for district ' . $district_id;
    }
    if ($profile_id !== '') {
      $description .= ' using the ' . $profile_id . ' profile';
    }
    $description .= ': ' . $state . '.';

    $details = [];
    $region = $preview['region'] ?? NULL;
    if (is_array($region) && is_string($region['region_name'] ?? NULL)) {
      $details[] = 'Region: ' . $region['region_name'] . '.';
    }
    elseif ($region === NULL) {
      $details[] = 'No geographic region is configured for this location.';
    }
    $elevation = (array) ($preview['elevation'] ?? []);
    if (isset($elevation['status'])) {
      $details[] = 'Elevation data is ' . self::humanStatus((string) $elevation['status']) . '.';
    }
    $blockers = array_values(array_filter(array_map(
      static fn(mixed $blocker): string => self::blocker((string) $blocker),
      (array) ($readiness['blockers'] ?? $preview['blockers'] ?? []),
    )));
    if ($blockers !== []) {
      $details[] = 'Prerequisites: ' . implode('; ', $blockers) . '.';
    }
    $details[] = 'This preview does not queue a job, create a district, or publish content.';

    return $description . ' ' . implode(' ', $details);
  }

  public static function retryFailure(string $scope, string $error): string {
    $label = $scope === 'district' ? 'district' : 'elevation';
    if (str_ends_with($error, '_missing')) {
      return sprintf('There is no saved %s job for that location, so nothing was retried. Inspect generation readiness first.', $label);
    }
    if (str_ends_with($error, '_retry_requires_failed_status')) {
      return sprintf('The %s job is not failed, so it was not retried. Inspect generation readiness for its current state.', $label);
    }
    if (str_ends_with($error, '_busy')) {
      return sprintf('The %s job is being updated now. Wait briefly, inspect readiness again, and retry if it is still failed.', $label);
    }
    if (str_ends_with($error, '_request_conflict')) {
      return 'The saved job request does not match this location. No retry was queued; inspect the job record before proceeding.';
    }
    return sprintf('The %s retry could not be queued. Inspect generation readiness and try again.', $label);
  }

  private static function job(string $label, array $job): string {
    if (($job['present'] ?? FALSE) !== TRUE) {
      return $label . ': no job has been queued';
    }
    $status = match ($job['status'] ?? NULL) {
      'ready' => 'complete',
      'pending' => 'waiting to run',
      'running' => 'in progress',
      'failed' => 'failed',
      default => 'in an unknown state',
    };
    $sentence = $label . ': ' . $status;
    if (isset($job['attempts']) && (int) $job['attempts'] > 0) {
      $sentence .= ' after ' . (int) $job['attempts'] . ' attempt' . ((int) $job['attempts'] === 1 ? '' : 's');
    }
    return $sentence . '.';
  }

  private static function blocker(string $blocker): string {
    return match ($blocker) {
      'district_job_missing' => 'the district job has not been queued',
      'district_job_pending' => 'the district job is waiting to run',
      'district_job_running' => 'the district job is still running',
      'district_job_failed' => 'the district job failed',
      'elevation_job_missing' => 'the elevation job has not been queued',
      'elevation_job_pending' => 'elevation data is still being prepared',
      'elevation_job_running' => 'elevation data is still being prepared',
      'elevation_job_failed' => 'the elevation job failed',
      'district_job_status_invalid', 'elevation_job_status_invalid', 'district_job_readiness_status_invalid' => 'a saved job record is inconsistent',
      'region_missing' => 'no geographic region is available',
      'elevation_pending' => 'elevation data is not ready yet',
      'elevation_partial' => 'elevation data is incomplete',
      'elevation_failed' => 'elevation data could not be prepared',
      'validation_failed' => 'the generation preview did not pass validation',
      default => 'an additional prerequisite needs attention',
    };
  }

  private static function humanStatus(string $status): string {
    return match ($status) {
      'ready' => 'ready',
      'pending' => 'being prepared',
      'partial' => 'incomplete',
      'failed' => 'unavailable because its job failed',
      default => 'not ready',
    };
  }

}
