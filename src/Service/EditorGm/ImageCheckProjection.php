<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;

/**
 * Projects visual coverage checks without blocking publication.
 *
 * Image warnings count toward completion, while N/A checks stay out of the
 * denominator. Missing canonical identities remain the responsibility of the
 * canonical identity checks, never this projection.
 */
final class ImageCheckProjection {

  public const CHECK_TYPE = 'image';
  public const SOURCE = 'object_image_validation';
  public const ROUTE = 'image_editor';

  private const SUBJECTS = ['actor', 'institution', 'task', 'objective'];

  private const LABELS = [
    'actor' => 'Actor portrait image linked',
    'institution' => 'Institution emblem image linked',
    'task' => 'Task visual targets have images',
    'objective' => 'Objective visual targets have images',
  ];

  /**
   * Builds one image validation check for a subject and its visual targets.
   *
   * @param array<int, array{type?: string, id?: string, role?: string}|string> $targets
   *   Canonical visual target references. A string entry must be "type:id".
   * @param array<string, mixed> $options
   *   Optional keys: label, pass_detail, warn_detail, na_detail, route,
   *   canonical_missing_state (warn or na).
   *
   * @return array<string, mixed>|NULL
   *   The canonical check row, or NULL without an image service/subject.
   */
  public static function evaluate(
    string $subject_type,
    string $subject_id,
    array $targets,
    ?ObjectImageValidationService $service,
    array $options = [],
  ): ?array {
    $subject_type = strtolower(trim($subject_type));
    $subject_id = trim($subject_id);
    if (!in_array($subject_type, self::SUBJECTS, TRUE)) {
      throw new \InvalidArgumentException('image_check_subject_invalid:' . $subject_type);
    }
    if ($service === NULL || $subject_id === '') {
      return NULL;
    }

    $canonical_missing_state = (string) ($options['canonical_missing_state'] ?? self::defaultCanonicalMissingState($subject_type));
    if (!in_array($canonical_missing_state, ['warn', 'na'], TRUE)) {
      throw new \InvalidArgumentException('image_check_missing_state_invalid:' . $canonical_missing_state);
    }

    $records = [];
    $seen = [];
    foreach ($targets as $target) {
      if (is_string($target)) {
        [$target_type, $target_id] = array_pad(explode(':', $target, 2), 2, '');
        $role = '';
      }
      elseif (is_array($target)) {
        $target_type = (string) ($target['type'] ?? ($target['family'] ?? ''));
        $target_id = (string) ($target['id'] ?? '');
        $role = (string) ($target['role'] ?? '');
      }
      else {
        continue;
      }
      $target_type = strtolower(trim($target_type));
      $target_id = trim($target_id);
      if ($target_id === '' || !in_array($target_type, ObjectImageTargetResolver::TARGET_TYPES, TRUE)) {
        continue;
      }
      $key = $target_type . ':' . $target_id;
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;

      $raw_state = 'na';
      $raw_reason = '';
      try {
        $result = $service->state($target_type, $target_id);
        $raw_state = (string) ($result['state'] ?? 'na');
        $raw_reason = (string) ($result['reason'] ?? '');
      }
      catch (\Throwable $exception) {
        $raw_reason = 'image_validation_error';
      }

      $state = $raw_state;
      if ($raw_state === 'fail') {
        // A missing canonical target is owned by canonical identity checks.
        $state = $canonical_missing_state;
        $raw_reason = $raw_reason !== '' ? $raw_reason : 'canonical_target_missing';
      }
      elseif (!in_array($raw_state, ['pass', 'warn'], TRUE)) {
        $state = 'na';
      }

      $records[] = [
        'type' => $target_type,
        'id' => $target_id,
        'role' => $role,
        'state' => $state,
        'reason' => $raw_reason,
      ];
    }

    $checked = 0;
    $passed = 0;
    $warned = [];
    foreach ($records as $record) {
      if ($record['state'] === 'na') {
        continue;
      }
      $checked++;
      if ($record['state'] === 'pass') {
        $passed++;
      }
      else {
        $warned[] = $record['type'] . ':' . $record['id'];
      }
    }

    if ($checked === 0) {
      $state = 'na';
    }
    elseif ($warned === []) {
      $state = 'pass';
    }
    else {
      $state = 'warn';
    }

    if ($state === 'pass') {
      $detail = (string) ($options['pass_detail'] ?? ($checked === 1
        ? 'The visual target image resolves.'
        : sprintf('%d/%d visual target images resolve.', $passed, $checked)));
    }
    elseif ($state === 'warn') {
      $detail = (string) ($options['warn_detail'] ?? sprintf(
        'Missing image for %s. Publishing is allowed, but visual coverage is incomplete.',
        implode(', ', $warned),
      ));
    }
    else {
      $detail = (string) ($options['na_detail'] ?? 'No visual targets are referenced.');
    }

    $evidence = [
      'targets' => $records,
      'checked' => $checked,
      'passed' => $passed,
      'warned' => count($warned),
    ];

    return EditorDraftStatusProjection::check(
      'image:' . $subject_type . ':' . $subject_id,
      self::CHECK_TYPE,
      (string) ($options['label'] ?? self::LABELS[$subject_type]),
      $state,
      [
        'object_type' => $subject_type,
        'object_id' => $subject_id,
        'detail' => $detail,
        'blocks_publish' => FALSE,
        'counts_toward_completion' => $state !== 'na',
        'source' => self::SOURCE,
        'evidence' => $evidence,
        'finding_code' => $state === 'warn' ? 'generated_image_missing' : NULL,
        'route' => (string) ($options['route'] ?? self::ROUTE),
        'resolution' => 'creative',
      ],
    );
  }

  /**
   * Builds one single-target check.
   *
   * @param array<string, mixed> $options
   *   Same options as evaluate().
   *
   * @return array<string, mixed>|NULL
   *   The canonical check row, or NULL without an image service/subject/target.
   */
  public static function evaluateTarget(
    string $subject_type,
    string $subject_id,
    string $target_type,
    string $target_id,
    ?ObjectImageValidationService $service,
    array $options = [],
  ): ?array {
    $target_id = trim($target_id);
    if ($target_id === '') {
      return NULL;
    }
    return self::evaluate($subject_type, $subject_id, [[
      'type' => $target_type,
      'id' => $target_id,
    ]], $service, $options);
  }

  private static function defaultCanonicalMissingState(string $subject_type): string {
    return in_array($subject_type, ['actor', 'institution'], TRUE) ? 'na' : 'warn';
  }

}
