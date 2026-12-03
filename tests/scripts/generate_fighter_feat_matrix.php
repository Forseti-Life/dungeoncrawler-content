<?php

declare(strict_types=1);

$output_path = $argv[1] ?? '/home/ubuntu/forseti.life/copilot-hq/features/dc-class-progression-audit/fighter-feat-matrix.json';
$rows = \Drupal::database()->select('dungeoncrawler_content_registry', 'r')
  ->fields('r', ['content_id', 'level', 'schema_data'])
  ->condition('content_type', 'feat')
  ->execute()
  ->fetchAll(\PDO::FETCH_ASSOC);

$feats = [];
foreach ($rows as $row) {
  $schema = json_decode((string) $row['schema_data'], TRUE);
  if (!is_array($schema)) {
    throw new \RuntimeException('Feat registry row did not decode: ' . $row['content_id']);
  }
  $feats[] = [
    'id' => (string) $row['content_id'],
    'level' => (int) $row['level'],
    'type' => strtolower((string) ($schema['type'] ?? '')),
    'class' => strtolower((string) ($schema['class_id'] ?? $schema['class'] ?? '')),
    'classes' => array_map('strtolower', (array) ($schema['classes'] ?? [])),
    'class_levels' => is_array($schema['class_levels'] ?? NULL) ? $schema['class_levels'] : [],
    'ancestry' => strtolower((string) ($schema['ancestry_id'] ?? $schema['ancestry'] ?? '')),
  ];
}

$candidate_ids = static function (array $pool, int $level): array {
  $ids = array_values(array_map(
    static fn(array $feat): string => $feat['id'],
    array_filter($pool, static fn(array $feat): bool => $feat['level'] <= $level)
  ));
  sort($ids, SORT_STRING);
  return $ids;
};

$fighter = array_values(array_map(
  static function (array $feat): array {
    $feat['level'] = (int) ($feat['class_levels']['fighter'] ?? $feat['level']);
    return $feat;
  },
  array_filter(
    $feats,
    static fn(array $feat): bool => $feat['type'] === 'class'
      && ($feat['class'] === 'fighter' || in_array('fighter', $feat['classes'], TRUE))
  )
));
$skill = array_values(array_filter(
  $feats,
  static fn(array $feat): bool => $feat['type'] === 'skill'
));
$general = array_values(array_filter(
  $feats,
  static fn(array $feat): bool => $feat['type'] === 'general'
));
$ancestry = [];
foreach ($feats as $feat) {
  if ($feat['type'] !== 'ancestry' || $feat['ancestry'] === '') {
    continue;
  }
  $ancestry[$feat['ancestry']][] = $feat;
}
ksort($ancestry);

/** @var \Drupal\dungeoncrawler_content\Service\FeatLibraryService $feat_library */
$feat_library = \Drupal::service('dungeoncrawler_content.feat_library');
/** @var \Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService $validator */
$validator = \Drupal::service('dungeoncrawler_content.character_creation_validation');
$evaluate_pool = static function (
  array $pool,
  array $character,
  int $level,
  array $owned_ids
) use ($validator): array {
  $eligible = [];
  $excluded = [];
  foreach ($pool as $feat) {
    $id = (string) ($feat['id'] ?? '');
    $reasons = [];
    if (in_array($id, $owned_ids, TRUE)) {
      $reasons[] = 'Already owned.';
    }
    $evaluation = $validator->evaluateFeatEligibilityAtLevel($feat, $character, $level);
    $reasons = array_values(array_unique(array_merge($reasons, $evaluation['reasons'])));
    if ($reasons === []) {
      $eligible[] = $id;
    }
    else {
      $excluded[] = ['id' => $id, 'reasons' => $reasons];
    }
  }
  sort($eligible, SORT_STRING);
  usort($excluded, static fn(array $left, array $right): int => strcasecmp($left['id'], $right['id']));
  return ['eligible' => $eligible, 'excluded' => $excluded];
};

$levels = [];
foreach (range(1, 20) as $level) {
  $ancestry_candidates = [];
  foreach ($ancestry as $ancestry_id => $pool) {
    $ancestry_candidates[$ancestry_id] = $candidate_ids($pool, $level);
  }
  $new_fighter = array_values(array_map(
    static fn(array $feat): string => $feat['id'],
    array_filter($fighter, static fn(array $feat): bool => $feat['level'] === $level)
  ));
  sort($new_fighter, SORT_STRING);
  $levels[(string) $level] = [
    'fighter_class_new_ids' => $new_fighter,
    'fighter_class_candidate_ids' => $candidate_ids($fighter, $level),
    'skill_candidate_ids' => $candidate_ids($skill, $level),
    'general_candidate_ids' => $candidate_ids($general, $level),
    'ancestry_candidate_ids' => $ancestry_candidates,
  ];
}

$ancestry_fixtures = [];
foreach (array_keys($ancestry) as $ancestry_id) {
  $character = [
    'class' => 'fighter',
    'subclass' => 'martial',
    'ancestry' => $ancestry_id,
    'level' => 1,
    'trained_skills' => ['athletics'],
    'class_feat' => 'power-attack',
    'general_feat' => 'toughness',
    'features' => [
      'feats' => [
        ['id' => 'power-attack'],
        ['id' => 'toughness'],
      ],
    ],
  ];
  $ancestry_fixtures[$ancestry_id] = [];
  foreach (range(1, 20) as $level) {
    $character['level'] = $level;
    $owned_ids = ['power-attack', 'toughness'];
    $ancestry_fixtures[$ancestry_id][(string) $level] = [
      'class_feat' => $evaluate_pool($feat_library->getClassFeats('fighter'), $character, $level, $owned_ids),
      'skill_feat' => $evaluate_pool($feat_library->getSkillFeats(), $character, $level, $owned_ids),
      'general_feat' => $evaluate_pool($feat_library->getGeneralFeats(), $character, $level, $owned_ids),
      'ancestry_feat' => $evaluate_pool($feat_library->getAncestryFeats($ancestry_id), $character, $level, $owned_ids),
    ];
  }
}

$class_feat_levels = [1, 2, 4, 6, 8, 10, 12, 14, 16, 18, 20];
$gap_levels = array_values(array_filter(
  array_slice($class_feat_levels, 1),
  static fn(int $level): bool => count($levels[(string) $level]['fighter_class_new_ids']) === 0
));
$report = [
  'schema_version' => 'fighter-feat-matrix-v1',
  'class_id' => 'fighter',
  'generated_at' => gmdate('c'),
  'registry_feat_count' => count($feats),
  'class_feat_required_levels' => $class_feat_levels,
  'class_feat_new_record_gap_levels' => $gap_levels,
  'levels' => $levels,
  'ancestry_audit_fixture' => [
    'class' => 'fighter',
    'subclass' => 'martial',
    'owned_feats' => ['power-attack', 'toughness'],
    'trained_skills' => ['athletics'],
    'results' => $ancestry_fixtures,
  ],
];

if (!is_dir(dirname($output_path))) {
  throw new \RuntimeException('Output directory does not exist: ' . dirname($output_path));
}
file_put_contents(
  $output_path,
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
);

echo json_encode([
  'path' => $output_path,
  'levels' => count($levels),
  'fighter_class_records' => count($fighter),
  'gap_levels' => $gap_levels,
  'ancestry_fixture_count' => count($ancestry_fixtures),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
