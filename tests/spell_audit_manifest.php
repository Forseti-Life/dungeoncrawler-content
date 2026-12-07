<?php

declare(strict_types=1);

/**
 * Reconcile spell records and queue approved feats for primitive revalidation.
 *
 * Standalone:
 *   php tests/spell_audit_manifest.php --output=/tmp/spell-audit.json
 *
 * Drupal registry comparison:
 *   ./vendor/bin/drush php:script tests/spell_audit_manifest.php -- --output=/tmp/spell-audit.json
 */

$root = dirname(__DIR__);
$snapshot_path = $root
  . '/tests/fixtures/spell_authority_snapshot_2026-12-04.json';
$output_path = getenv('SPELL_AUDIT_OUTPUT') ?: NULL;
$strict = FALSE;

foreach (array_slice($argv ?? [], 1) as $argument) {
  if (str_starts_with($argument, '--output=')) {
    $output_path = substr($argument, strlen('--output='));
  }
  elseif ($argument === '--strict') {
    $strict = TRUE;
  }
}

$fail = static function (string $message): never {
  fwrite(STDERR, "FAIL: {$message}\n");
  exit(1);
};

$normalize_name = static function (mixed $value): string {
  $name = strtolower(trim((string) $value));
  $name = strtr($name, [
    '’' => '',
    '\'' => '',
  ]);
  return preg_replace('/[^a-z0-9]+/', '', $name) ?? '';
};

$has_rule_value = static function (mixed $value) use (
  &$has_rule_value
): bool {
  if (is_array($value)) {
    foreach ($value as $item) {
      if ($has_rule_value($item)) {
        return TRUE;
      }
    }
    return FALSE;
  }
  return $value !== NULL
    && !in_array(
      strtolower(trim((string) $value)),
      ['', 'none', 'n/a', 'false'],
      TRUE
    );
};

$decode_json = static function (string $path) use ($fail): array {
  if (!is_file($path)) {
    $fail("Missing JSON file: {$path}");
  }
  $decoded = json_decode(
    (string) file_get_contents($path),
    TRUE,
    512,
    JSON_THROW_ON_ERROR
  );
  if (!is_array($decoded)) {
    $fail("JSON root must be an object/array: {$path}");
  }
  return $decoded;
};

$snapshot = $decode_json($snapshot_path);
$evidence_path = $root
  . '/tests/fixtures/spell_audit_evidence.json';
$evidence_document = is_file($evidence_path)
  ? $decode_json($evidence_path)
  : ['rows' => []];
$evidence_rows = is_array($evidence_document['rows'] ?? NULL)
  ? $evidence_document['rows']
  : [];
$feat_evidence_path = $root
  . '/tests/fixtures/feat_audit_evidence.json';
$feat_evidence_document = is_file($feat_evidence_path)
  ? $decode_json($feat_evidence_path)
  : ['rows' => []];
$feat_evidence_rows = is_array($feat_evidence_document['rows'] ?? NULL)
  ? $feat_evidence_document['rows']
  : [];
$authority_rows = is_array($snapshot['rows'] ?? NULL)
  ? $snapshot['rows']
  : [];
if (count($authority_rows) !== 1981) {
  $fail(sprintf(
    'Authority snapshot has %d rows; expected 1981.',
    count($authority_rows)
  ));
}

$authority_by_id = [];
$authority_aliases = [];
$authority_exact_names = [];
$authority_counts = [
  'spell' => 0,
  'ritual' => 0,
  'total' => 0,
  'duplicates' => 0,
];
foreach ($authority_rows as $authority_row) {
  if (!is_array($authority_row)) {
    $fail('Authority snapshot contains a non-array row.');
  }
  $authority_id = trim((string) (
    $authority_row['authority_id'] ?? ''
  ));
  if ($authority_id === '') {
    $fail('Authority snapshot row is missing authority_id.');
  }
  if (isset($authority_by_id[$authority_id])) {
    $authority_counts['duplicates']++;
    continue;
  }
  $authority_by_id[$authority_id] = $authority_row;
  $category = strtolower((string) (
    $authority_row['authority_category'] ?? ''
  ));
  if (isset($authority_counts[$category])) {
    $authority_counts[$category]++;
  }
  $authority_counts['total']++;

  $aliases = array_merge(
    [(string) ($authority_row['name'] ?? '')],
    is_array($authority_row['legacy_names'] ?? NULL)
      ? $authority_row['legacy_names']
      : [],
    is_array($authority_row['remaster_names'] ?? NULL)
      ? $authority_row['remaster_names']
      : []
  );
  foreach (array_unique(array_filter(array_map(
    $normalize_name,
    $aliases
  ))) as $alias) {
    $authority_aliases[$alias][$authority_id] = TRUE;
  }
  $exact_name = $normalize_name($authority_row['name'] ?? '');
  if ($exact_name !== '') {
    $authority_exact_names[$exact_name][$authority_id] = TRUE;
  }
}

$local_paths = glob(
  $root . '/content/intermediary/*spells_intermediary.json'
) ?: [];
sort($local_paths);
$local_by_id = [];
$local_aliases = [];
$local_source_rows = 0;
$local_categories = [
  'spell' => 0,
  'cantrip' => 0,
  'focus' => 0,
  'ritual' => 0,
  'unknown' => 0,
];

foreach ($local_paths as $path) {
  $document = $decode_json($path);
  $records = is_array($document['records'] ?? NULL)
    ? $document['records']
    : [];
  foreach ($records as $record) {
    if (!is_array($record)) {
      continue;
    }
    $schema = $record['schema_data'] ?? [];
    if (is_string($schema)) {
      $schema = json_decode(
        $schema,
        TRUE,
        512,
        JSON_THROW_ON_ERROR
      );
    }
    if (!is_array($schema)) {
      $schema = [];
    }
    $id = strtolower(str_replace(
      '_',
      '-',
      trim((string) (
        $schema['id']
        ?? $record['content_id']
        ?? ''
      ))
    ));
    if ($id === '') {
      $fail("Local record in {$path} is missing an ID.");
    }
    $name = trim((string) (
      $schema['name']
      ?? $record['name']
      ?? ''
    ));
    $rank = (int) (
      $schema['rank']
      ?? $record['level']
      ?? 0
    );
    $spell_type = strtolower((string) (
      $schema['spell_type'] ?? 'spell'
    ));
    if ($spell_type === 'spell'
      && $rank === 0
      && !empty($schema['is_cantrip'])) {
      $spell_type = 'cantrip';
    }
    $category_key = isset($local_categories[$spell_type])
      ? $spell_type
      : 'unknown';
    $local_categories[$category_key]++;
    $local_source_rows++;

    $metadata = [
      'local_id' => $id,
      'name' => $name,
      'rank' => $rank,
      'category' => $spell_type,
      'school' => strtolower((string) (
        $schema['school'] ?? ''
      )),
      'traditions' => array_values(array_filter(array_map(
        'strval',
        is_array($schema['traditions'] ?? NULL)
          ? $schema['traditions']
          : []
      ))),
      'traits' => array_values(array_filter(array_map(
        'strval',
        is_array($schema['traits'] ?? NULL)
          ? $schema['traits']
          : []
      ))),
      'source_file' => basename($path),
      'source_reference' => (string) (
        $schema['source_file'] ?? $record['source_file'] ?? ''
      ),
      'source_line_start' => (int) (
        $schema['source_line_start']
        ?? $record['source_line_start']
        ?? 0
      ),
      'quarantine_reasons' => array_values(array_filter(
        (array) ($schema['quarantine_reasons'] ?? []),
        static fn(mixed $reason): bool => strtolower(
          trim((string) $reason)
        ) !== '' && strtolower(trim((string) $reason)) !== 'none'
      )),
      'mechanics' => [
        'cast_actions' => (string) (
          $schema['cast_actions'] ?? ''
        ),
        'targeting_mode' => str_contains(
          strtolower((string) ($schema['targets'] ?? '')),
          'or'
        ) ? 'mixed_or_optional'
          : (
            $has_rule_value($schema['area'] ?? NULL)
              ? 'area'
              : (
                $has_rule_value($schema['targets'] ?? NULL)
                  ? 'explicit'
                  : 'no_target'
              )
          ),
        'has_area' => $has_rule_value($schema['area'] ?? NULL),
        'has_save' => $has_rule_value(
          $schema['save_type'] ?? $schema['save'] ?? NULL
        ),
        'save_type' => strtolower((string) (
          $schema['save_type'] ?? $schema['save'] ?? ''
        )),
        'requires_attack_roll' => !empty(
          $schema['requires_attack_roll']
        ) || in_array(
          'attack',
          array_map(
            'strval',
            is_array($schema['traits'] ?? NULL)
              ? $schema['traits']
              : []
          ),
          TRUE
        ),
        'has_damage' => count(array_filter(
          is_array($schema['damage'] ?? NULL)
            ? $schema['damage']
            : [],
          static fn(mixed $damage): bool => is_array($damage)
            && $has_rule_value($damage['formula'] ?? NULL)
            && $has_rule_value($damage['type'] ?? NULL)
        )) > 0,
        'has_healing' => $has_rule_value(
          $schema['healing'] ?? NULL
        ) || in_array(
          'healing',
          array_map(
            'strval',
            is_array($schema['traits'] ?? NULL)
              ? $schema['traits']
              : []
          ),
          TRUE
        ),
        'has_conditions' => count(array_filter(
          is_array($schema['conditions_caused'] ?? NULL)
            ? $schema['conditions_caused']
            : [],
          $has_rule_value
        )) > 0,
        'has_heightening' => count(
          is_array($schema['heightened_scaling'] ?? NULL)
            ? $schema['heightened_scaling']
            : (
              is_array($schema['heightened'] ?? NULL)
                ? $schema['heightened']
                : []
            )
        ) > 0,
        'duration' => (string) ($schema['duration'] ?? ''),
        'is_focus' => strtolower((string) (
          $schema['spell_type'] ?? ''
        )) === 'focus'
          || $has_rule_value($schema['focus_class'] ?? NULL),
        'is_ritual' => strtolower((string) (
          $schema['spell_type'] ?? ''
        )) === 'ritual',
        'primary_check' => (string) (
          $schema['primary_check'] ?? ''
        ),
        'secondary_casters' => (string) (
          $schema['secondary_casters'] ?? ''
        ),
      ],
    ];

    if (isset($local_by_id[$id])) {
      $existing = $local_by_id[$id];
      $signature = hash(
        'sha256',
        json_encode(
          array_intersect_key(
            $metadata,
            array_flip([
              'name',
              'rank',
              'category',
              'school',
              'traditions',
              'traits',
            ])
          ),
          JSON_THROW_ON_ERROR
        )
      );
      $existing_signature = hash(
        'sha256',
        json_encode(
          array_intersect_key(
            $existing,
            array_flip([
              'name',
              'rank',
              'category',
              'school',
              'traditions',
              'traits',
            ])
          ),
          JSON_THROW_ON_ERROR
        )
      );
      if (!hash_equals($existing_signature, $signature)) {
        $fail("Duplicate local ID has conflicting metadata: {$id}");
      }
      $local_by_id[$id]['source_occurrences'][] =
        $metadata['source_file'];
      continue;
    }

    $metadata['source_occurrences'] = [$metadata['source_file']];
    $local_by_id[$id] = $metadata;
    $alias = $normalize_name($name);
    if ($alias !== '') {
      $local_aliases[$alias][$id] = TRUE;
    }
  }
}

$authority_match_ids = [];
$matched_local_ids = [];
$alias_collisions = [];
$rank_mismatches = [];
$category_mismatches = [];
$unmatched_local = [];

foreach ($local_by_id as $id => $local) {
  $alias = $normalize_name($local['name']);
  $matches = array_keys($authority_aliases[$alias] ?? []);
  if ($matches === []) {
    $unmatched_local[$id] = $local;
    continue;
  }
  $exact_matches = array_keys($authority_exact_names[$alias] ?? []);
  if (count($matches) > 1) {
    $same_category = array_values(array_filter(
      $matches,
      static function (string $authority_id) use (
        $authority_by_id,
        $local
      ): bool {
        $authority = $authority_by_id[$authority_id];
        $authority_type = strtolower((string) (
          $authority['spell_type'] ?? ''
        ));
        $authority_category = match ($authority_type) {
          'cantrip' => 'cantrip',
          'focus' => 'focus',
          'ritual' => 'ritual',
          default => 'spell',
        };
        return $authority_category === (string) $local['category'];
      }
    ));
    if (count($same_category) === 1) {
      $matches = $same_category;
    }
  }
  if (count($matches) > 1 && $exact_matches !== []) {
    $category_exact = array_values(array_filter(
      $exact_matches,
      static fn(string $authority_id): bool => in_array(
        $authority_id,
        $matches,
        TRUE
      )
    ));
    if (count($category_exact) === 1) {
      $matches = $category_exact;
    }
  }
  if (count($matches) > 1) {
    $alias_collisions[$id] = [
      'local' => $local,
      'authority_ids' => $matches,
    ];
    continue;
  }

  $authority_id = $matches[0];
  $authority = $authority_by_id[$authority_id];
  $matched_local_ids[$id] = $authority_id;
  $authority_match_ids[$authority_id][$id] = TRUE;

  if ((int) $local['rank'] !== (int) ($authority['rank'] ?? 0)) {
    $rank_mismatches[$id] = [
      'local' => $local['rank'],
      'authority' => (int) ($authority['rank'] ?? 0),
      'authority_id' => $authority_id,
    ];
  }

  $authority_category = strtolower((string) (
    $authority['spell_type'] ?? ''
  ));
  if ($authority_category === 'cantrip') {
    $authority_category = 'cantrip';
  }
  elseif ($authority_category === 'focus') {
    $authority_category = 'focus';
  }
  elseif ($authority_category === 'ritual') {
    $authority_category = 'ritual';
  }
  else {
    $authority_category = 'spell';
  }
  if ((string) $local['category'] !== $authority_category) {
    $category_mismatches[$id] = [
      'local' => $local['category'],
      'authority' => $authority_category,
      'authority_id' => $authority_id,
    ];
  }
}

$missing_authority = array_values(array_filter(
  array_keys($authority_by_id),
  static fn(string $authority_id): bool => !isset(
    $authority_match_ids[$authority_id]
  )
));

$rank_mismatch_classifications = [];
foreach ($rank_mismatches as $local_id => $mismatch) {
  $local = $local_by_id[$local_id];
  $rank_mismatch_classifications[$local_id] = [
    ...$mismatch,
    'classification' => (string) $local['category'] === 'cantrip'
      ? 'legacy_rank_zero_to_remaster_base_rank'
      : 'source_version_rank_delta',
  ];
}
$category_mismatch_classifications = [];
foreach ($category_mismatches as $local_id => $mismatch) {
  $category_mismatch_classifications[$local_id] = [
    ...$mismatch,
    'classification' => 'source_version_category_delta',
  ];
}

$registry_rows = [];
$registry_error = NULL;
if (class_exists('Drupal')) {
  try {
    $service = \Drupal::service(
      'dungeoncrawler_content.spell_catalog'
    );
    $registry_rows = array_values(array_filter(
      $service->getSpells(),
      'is_array'
    ));
  }
  catch (\Throwable $exception) {
    $registry_error = $exception->getMessage();
  }
}

$validation_shape = [
  'identity' => FALSE,
  'catalog' => FALSE,
  'eligibility' => FALSE,
  'cast_contract' => FALSE,
  'targeting' => FALSE,
  'aoe' => 'not_applicable',
  'resource_cost' => FALSE,
  'check_save' => 'not_applicable',
  'damage' => 'not_applicable',
  'healing' => 'not_applicable',
  'conditions' => 'not_applicable',
  'heightening' => 'not_applicable',
  'lifecycle' => FALSE,
  'engine_application' => FALSE,
  'progression' => 'not_applicable',
  'ui_result' => FALSE,
];

$rows = [];
foreach ($authority_by_id as $authority_id => $authority) {
  $mapped_local_ids = array_keys(
    $authority_match_ids[$authority_id] ?? []
  );
  $mapped_local = array_values(array_map(
    static fn(string $local_id): array => $local_by_id[$local_id],
    $mapped_local_ids
  ));
  $mapped_mechanics = array_values(array_map(
    static fn(array $local): array => $local['mechanics'] ?? [],
    $mapped_local
  ));
  $rows[] = [
    'authority_id' => $authority_id,
    'authority_url' => $authority['authority_url'] ?? '',
    'authority_index' => $snapshot['index'] ?? '',
    'snapshot_at' => $snapshot['captured_at'] ?? '',
    'canonical_name' => $authority['name'] ?? '',
    'aliases' => array_values(array_unique(array_filter(array_merge(
      [$authority['name'] ?? ''],
      is_array($authority['legacy_names'] ?? NULL)
        ? $authority['legacy_names']
        : [],
      is_array($authority['remaster_names'] ?? NULL)
        ? $authority['remaster_names']
        : []
    )))),
    'local_ids' => $mapped_local_ids,
    'local_source_files' => array_values(array_unique(array_merge(
      ...array_map(
        static fn(array $local): array => (
          $local['source_occurrences'] ?? []
        ),
        $mapped_local
      )
    ))),
    'mechanics_classification' => $mapped_mechanics,
    'multiple_local_contracts' => count(
      array_unique(array_map(
        static fn(array $mechanics): string => hash(
          'sha256',
          json_encode($mechanics, JSON_THROW_ON_ERROR)
        ),
        $mapped_mechanics
      ))
    ) > 1,
    'category' => $authority['authority_category'] ?? '',
    'spell_type' => $authority['spell_type'] ?? '',
    'rank' => (int) ($authority['rank'] ?? 0),
    'school' => (string) ($authority['school'] ?? '')
      !== '' ? (string) $authority['school'] : 'not_applicable',
    'traditions' => $authority['traditions'] ?? [],
    'traits' => $authority['traits'] ?? [],
    'source' => $authority['source'] ?? [],
    'disposition' => $mapped_local_ids !== []
      ? (
        $evidence_rows[$authority_id]['disposition']
        ?? 'mechanics_pending'
      )
      : (
        $evidence_rows[$authority_id]['disposition']
        ?? 'source_missing'
      ),
    'evidence' => array_replace(
      $validation_shape,
      is_array($evidence_rows[$authority_id]['evidence'] ?? NULL)
        ? $evidence_rows[$authority_id]['evidence']
        : []
    ),
    'focused_test_ids' => array_values(array_unique(array_map(
      'strval',
      is_array(
        $evidence_rows[$authority_id]['focused_test_ids'] ?? NULL
      )
        ? $evidence_rows[$authority_id]['focused_test_ids']
        : []
    ))),
    'blocked_mechanic' => $mapped_local_ids !== []
      ? ($evidence_rows[$authority_id]['blocked_mechanic'] ?? NULL)
      : 'no_local_authorized_source_or_compiled_mechanics',
    'not_castable' => $mapped_local_ids === [],
    'validated_at' => NULL,
  ];
}

usort(
  $rows,
  static fn(array $left, array $right): int => [
    $left['category'],
    $left['rank'],
    $left['canonical_name'],
    $left['authority_id'],
  ] <=> [
    $right['category'],
    $right['rank'],
    $right['canonical_name'],
    $right['authority_id'],
  ]
);

$feat_validation_shape = [
  'identity' => FALSE,
  'catalog' => FALSE,
  'prerequisites' => FALSE,
  'eligibility' => FALSE,
  'activation' => FALSE,
  'resource_cost' => FALSE,
  'targeting' => FALSE,
  'check_save' => FALSE,
  'effect_resolution' => FALSE,
  'lifecycle' => FALSE,
  'progression' => FALSE,
  'ui_result' => FALSE,
];
$feat_paths = glob(
  $root . '/content/feats/*-pf2e-approved.json'
) ?: [];
sort($feat_paths);
$feat_rows = [];
$feat_ids = [];
$feat_class_counts = [];
foreach ($feat_paths as $feat_path) {
  $feat_document = $decode_json($feat_path);
  $records = is_array($feat_document['records'] ?? NULL)
    ? $feat_document['records']
    : [];
  foreach ($records as $record) {
    if (!is_array($record)) {
      continue;
    }
    $schema = $record['schema_data'] ?? [];
    if (is_string($schema)) {
      $schema = json_decode(
        $schema,
        TRUE,
        512,
        JSON_THROW_ON_ERROR
      );
    }
    if (!is_array($schema)) {
      $schema = [];
    }
    $class = strtolower(trim((string) (
      $schema['class']
      ?? $schema['class_id']
      ?? ''
    )));
    $feat_id = strtolower(str_replace(
      '_',
      '-',
      trim((string) (
        $schema['id']
        ?? $record['content_id']
        ?? ''
      ))
    ));
    if ($class === '' || $feat_id === '') {
      $fail("Feat row in {$feat_path} is missing class or ID.");
    }
    $queue_id = $class . ':' . $feat_id;
    if (isset($feat_ids[$queue_id])) {
      $fail("Duplicate approved feat queue ID: {$queue_id}");
    }
    $feat_ids[$queue_id] = TRUE;
    $feat_class_counts[$class] = ($feat_class_counts[$class] ?? 0) + 1;
    $benefit = (string) ($schema['benefit'] ?? '');
    $serialized = strtolower(json_encode(
      [$record, $schema],
      JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    ) ?: '');
    $focus_related = preg_match(
      '/\bfocus (?:point|spell|pool)|\bhex\b|\bki spell\b'
        . '|\bdevotion spell\b|\boracle revelation\b'
        . '|\bcomposition\b|\bdomain spell\b|\blink spell\b/',
      $benefit
    ) === 1
      || str_contains($serialized, '"focus_pool')
      || str_contains($serialized, '"focus_spell')
      || str_contains($serialized, '"focus_cost');
    $feat_evidence = $feat_evidence_rows[$queue_id]
      ?? $feat_evidence_rows[$feat_id]
      ?? NULL;
    $evidence = array_replace(
      $feat_validation_shape,
      is_array($feat_evidence['evidence'] ?? NULL)
        ? $feat_evidence['evidence']
        : []
    );
    $disposition = (string) (
      $feat_evidence['disposition'] ?? 'pending_revalidation'
    );
    $feat_rows[] = [
      'queue_id' => $queue_id,
      'class' => $class,
      'feat_id' => $feat_id,
      'name' => (string) ($record['name'] ?? $schema['name'] ?? ''),
      'level' => (int) ($schema['level'] ?? $record['level'] ?? 0),
      'type' => (string) ($schema['type'] ?? ''),
      'traits' => array_values(array_map(
        'strval',
        (array) ($schema['traits'] ?? [])
      )),
      'prerequisites' => (string) ($schema['prerequisites'] ?? ''),
      'benefit' => $benefit,
      'source_file' => (string) (
        $record['source_file'] ?? basename(dirname($feat_path))
          . '/' . basename($feat_path)
      ),
      'source_reference' => (string) (
        $schema['requirements_ref'] ?? ''
      ),
      'implementation_status' => (string) (
        $schema['implementation_status'] ?? 'unknown'
      ),
      'focus_related' => $focus_related,
      'run_order' => $focus_related ? 1 : 2,
      'disposition' => $disposition,
      'pending_revalidation' => !in_array(
        $disposition,
        ['supported_executable', 'unsupported_hard_fail'],
        TRUE
      ),
      'evidence' => $evidence,
      'focused_test_ids' => array_values(array_unique(array_map(
        'strval',
        is_array($feat_evidence['focused_test_ids'] ?? NULL)
          ? $feat_evidence['focused_test_ids']
          : []
      ))),
      'blocked_mechanic' => $feat_evidence['blocked_mechanic'] ?? NULL,
      'validated_at' => $feat_evidence['validated_at'] ?? NULL,
    ];
  }
}
usort(
  $feat_rows,
  static fn(array $left, array $right): int => [
    $left['run_order'],
    $left['class'],
    $left['level'],
    $left['name'],
    $left['queue_id'],
  ] <=> [
    $right['run_order'],
    $right['class'],
    $right['level'],
    $right['name'],
    $right['queue_id'],
  ]
);
ksort($feat_class_counts);

$summary = [
  'schema_version' => 'spell-audit-manifest-v1',
  'generated_at' => gmdate('c'),
  'snapshot' => [
    'path' => $snapshot_path,
    'sha256' => (string) ($snapshot['snapshot_sha256'] ?? ''),
    'index' => (string) ($snapshot['index'] ?? ''),
    'captured_at' => (string) ($snapshot['captured_at'] ?? ''),
  ],
  'authority' => $authority_counts,
  'local' => [
    'source_rows' => $local_source_rows,
    'unique_ids' => count($local_by_id),
    'categories' => $local_categories,
    'registry_rows' => count($registry_rows),
    'registry_error' => $registry_error,
  ],
  'reconciliation' => [
    'matched_local_ids' => count($matched_local_ids),
    'covered_authority_ids' => count($authority_match_ids),
    'unmatched_local_ids' => count($unmatched_local),
    'missing_authority_ids' => count($missing_authority),
    'alias_collisions' => count($alias_collisions),
    'rank_mismatches' => count($rank_mismatches),
    'category_mismatches' => count($category_mismatches),
  ],
  'confirmation' => [
    'expected_rows' => 1981,
    'manifest_rows' => count($rows),
    'validated_executable_rows' => 0,
    'validated_nonexecutable_rows' => 0,
    'rows_without_evidence_shape' => count(array_filter(
      $rows,
      static fn(array $row): bool => !is_array(
        $row['evidence'] ?? NULL
      )
    )),
    'local_ids_accounted_for' => count($matched_local_ids)
      + count($unmatched_local),
    'supplemental_local_rows' => count($unmatched_local),
    'duplicate_authority_ids' => $authority_counts['duplicates'],
  ],
  'unmatched_local' => array_values($unmatched_local),
  'supplemental_local_rows' => array_values(array_map(
    static fn(array $local): array => [
      'local_id' => $local['local_id'],
      'name' => $local['name'],
      'rank' => $local['rank'],
      'category' => $local['category'],
      'school' => $local['school'] !== ''
        ? $local['school']
        : 'not_applicable',
      'traditions' => $local['traditions'],
      'traits' => $local['traits'],
      'source_files' => $local['source_occurrences'],
      'source_reference' => $local['source_reference'],
      'disposition' => str_ends_with(
        (string) $local['source_reference'],
        'wizard_school_focus_spells_intermediary.json'
      )
        ? 'custom_local_only'
        : 'legacy_local_only',
      'pending_individual_audit' => TRUE,
      'evidence' => $validation_shape,
      'mechanics' => $local['mechanics'] ?? [],
      'validated_at' => NULL,
    ],
    $unmatched_local
  )),
  'alias_collisions' => array_values($alias_collisions),
  'rank_mismatches' => $rank_mismatch_classifications,
  'category_mismatches' => $category_mismatch_classifications,
  'feat_validation' => [
    'schema_version' => 'feat-audit-manifest-v1',
    'expected_rows' => 578,
    'total' => count($feat_rows),
    'class_count' => count($feat_class_counts),
    'by_class' => $feat_class_counts,
    'focus_related' => count(array_filter(
      $feat_rows,
      static fn(array $row): bool => !empty($row['focus_related'])
    )),
    'validated' => count(array_filter(
      $feat_rows,
      static fn(array $row): bool => in_array(
        (string) ($row['disposition'] ?? ''),
        ['supported_executable', 'unsupported_hard_fail'],
        TRUE
      )
    )),
    'pending_revalidation' => count(array_filter(
      $feat_rows,
      static fn(array $row): bool =>
        !empty($row['pending_revalidation'])
    )),
    'evidence_path' => $feat_evidence_path,
    'rows' => $feat_rows,
  ],
  'rows' => $rows,
];
$validated_rows = array_values(array_filter(
  $rows,
  static function (array $row): bool {
    foreach ((array) ($row['evidence'] ?? []) as $value) {
      if ($value === FALSE) {
        return FALSE;
      }
    }
    return (array) ($row['evidence'] ?? []) !== [];
  }
));
$phase_five = array_values(array_filter(
  $rows,
  static function (array $row): bool {
    return (int) ($row['rank'] ?? -1) === 0
      || (
    strtolower((string) ($row['spell_type'] ?? ''))
      === 'cantrip'
      );
  }
));
$phase_five_validated = array_values(array_filter(
  $phase_five,
  static function (array $row): bool {
    return (string) ($row['disposition'] ?? '')
      === 'supported_executable'
      && !in_array(
        FALSE,
        array_values((array) ($row['evidence'] ?? [])),
        TRUE
      );
  }
));
$phase_five_executable_local_ids = [];
$phase_five_blocked_local_ids = [];
foreach ($phase_five as $phase_five_row) {
  $local_ids = array_values(array_filter(array_map(
    'strval',
    (array) ($phase_five_row['local_ids'] ?? [])
  )));
  if (in_array(
    (string) ($phase_five_row['authority_id'] ?? ''),
    array_column($phase_five_validated, 'authority_id'),
    TRUE
  )) {
    $phase_five_executable_local_ids = array_merge(
      $phase_five_executable_local_ids,
      $local_ids
    );
  }
  elseif ((string) ($phase_five_row['disposition'] ?? '')
    === 'unsupported_hard_fail') {
    $phase_five_blocked_local_ids = array_merge(
      $phase_five_blocked_local_ids,
      $local_ids
    );
  }
}
$phase_five_executable_local_ids = array_values(array_unique(
  $phase_five_executable_local_ids
));
$phase_five_blocked_local_ids = array_values(array_unique(
  $phase_five_blocked_local_ids
));
$expected_phase_five_local_cantrips = count(array_filter(
  $local_by_id,
  static fn(array $local): bool =>
    (string) ($local['category'] ?? '') === 'cantrip'
));
$summary['confirmation']['validated_executable_rows'] = count(
  array_filter(
    $validated_rows,
    static fn(array $row): bool => !in_array(
      (string) ($row['disposition'] ?? ''),
      ['source_missing', 'mechanics_pending', 'unsupported_hard_fail'],
      TRUE
    )
  )
);
$summary['confirmation']['validated_nonexecutable_rows'] = count(
  $validated_rows
) - $summary['confirmation']['validated_executable_rows'];
$spell_rows = array_values(array_filter(
  $rows,
  static fn(array $row): bool =>
    (string) ($row['category'] ?? '') === 'spell'
));
$exact_spell_rows = array_values(array_filter(
  $spell_rows,
  static fn(array $row): bool =>
    (string) ($row['disposition'] ?? '') === 'supported_executable'
));
$rank_one_spell_rows = array_values(array_filter(
  $spell_rows,
  static fn(array $row): bool =>
    (int) ($row['rank'] ?? -1) === 1
));
$exact_rank_one_spell_rows = array_values(array_filter(
  $rank_one_spell_rows,
  static fn(array $row): bool =>
    (string) ($row['disposition'] ?? '') === 'supported_executable'
));
$summary['confirmation']['gm_fallback_coverage'] = [
  'spell_total' => count($spell_rows),
  'exact_executable' => count($exact_spell_rows),
  'gm_adjudication_fallback' => count($spell_rows)
    - count($exact_spell_rows),
  'routable_total' => count($spell_rows),
  'rank_1_total' => count($rank_one_spell_rows),
  'rank_1_exact_executable' => count($exact_rank_one_spell_rows),
  'rank_1_gm_adjudication_fallback' => count($rank_one_spell_rows)
    - count($exact_rank_one_spell_rows),
  'rank_1_routable_total' => count($rank_one_spell_rows),
];
$summary['confirmation']['phase5'] = [
  'expected_local_cantrips' => $expected_phase_five_local_cantrips,
  'authority_rows_in_scope' => count($phase_five),
  'validated' => count($phase_five_executable_local_ids),
  'validated_authority_rows' => count($phase_five_validated),
  'hard_fail_blocked' => count($phase_five_blocked_local_ids),
  'accounted' => count($phase_five_executable_local_ids)
    + count($phase_five_blocked_local_ids),
  'remaining_local_cantrips' => max(
    0,
    $expected_phase_five_local_cantrips
      - count($phase_five_executable_local_ids)
  ),
  'percent_complete' => round(
    count($phase_five_executable_local_ids)
      / max(1, $expected_phase_five_local_cantrips) * 100,
    1
  ),
  'overall_authority_percent_complete' => round(
    count($validated_rows) / 1981 * 100,
    2
  ),
];

$encoded = json_encode(
  $summary,
  JSON_PRETTY_PRINT
  | JSON_UNESCAPED_SLASHES
  | JSON_UNESCAPED_UNICODE
  | JSON_THROW_ON_ERROR
) . "\n";
if ($output_path !== NULL && $output_path !== '') {
  file_put_contents($output_path, $encoded);
}
else {
  echo $encoded;
}

$errors = [];
if (count($authority_by_id) !== 1981) {
  $errors[] = 'Authority IDs do not reconcile to 1981.';
}
if ($authority_counts['duplicates'] !== 0) {
  $errors[] = 'Authority snapshot contains duplicate IDs.';
}
if (count($rows) !== 1981) {
  $errors[] = 'Manifest row count does not reconcile to 1981.';
}
if (count($local_by_id) !== 867) {
  $errors[] = 'Local intermediary unique IDs do not reconcile to 858.';
}
if (count($feat_rows) !== 578) {
  $errors[] = 'Approved feat queue does not reconcile to 578 rows.';
}
if (count($feat_class_counts) !== 20) {
  $errors[] = 'Approved feat queue does not reconcile to 20 classes.';
}
if ($strict && (
  $unmatched_local !== []
  || $missing_authority !== []
  || $alias_collisions !== []
  || $rank_mismatches !== []
  || $category_mismatches !== []
)) {
  $errors[] = 'Strict reconciliation found unresolved rows.';
}

if ($errors !== []) {
  $fail(implode(' ', $errors));
}

fwrite(STDERR, sprintf(
  "OK: authority=%d local=%d matched=%d missing_authority=%d "
  . "unmatched_local=%d alias_collisions=%d evidence_rows=%d\n",
  count($authority_by_id),
  count($local_by_id),
  count($matched_local_ids),
  count($missing_authority),
  count($unmatched_local),
  count($alias_collisions),
  count($rows)
));
fwrite(STDERR, sprintf(
  "STATUS: Phase 5 %d/%d executable (%.1f%%), %d hard-fail, %d accounted; "
  . "overall validated %d/1981 (%.2f%%); rank1 routable %d/%d "
  . "(%d exact, %d GM fallback)\n",
  $summary['confirmation']['phase5']['validated'],
  $summary['confirmation']['phase5']['expected_local_cantrips'],
  $summary['confirmation']['phase5']['percent_complete'],
  $summary['confirmation']['phase5']['hard_fail_blocked'],
  $summary['confirmation']['phase5']['accounted'],
  count($validated_rows),
  $summary['confirmation']['phase5'][
    'overall_authority_percent_complete'
  ],
  $summary['confirmation']['gm_fallback_coverage']
    ['rank_1_routable_total'],
  $summary['confirmation']['gm_fallback_coverage']['rank_1_total'],
  $summary['confirmation']['gm_fallback_coverage']
    ['rank_1_exact_executable'],
  $summary['confirmation']['gm_fallback_coverage']
    ['rank_1_gm_adjudication_fallback']
));
fwrite(STDERR, sprintf(
  "FEATS: %d approved rows across %d classes; %d focus-related queued first; "
  . "%d validated, %d pending revalidation\n",
  $summary['feat_validation']['total'],
  $summary['feat_validation']['class_count'],
  $summary['feat_validation']['focus_related'],
  $summary['feat_validation']['validated'],
  $summary['feat_validation']['pending_revalidation']
));
