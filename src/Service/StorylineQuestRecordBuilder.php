<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Builds the quest record a storyline task is published as.
 *
 * Everything in the record comes from the task's own draft rows. Nothing is
 * invented: a row with no type, target or player action stays without one
 * and fails the canonical objective contract when it is validated.
 */
final class StorylineQuestRecordBuilder {

  /**
   * The draft field that carries each objective type's target, and the
   * canonical fields it fills.
   */
  private const DRAFT_TARGET_FIELDS = [
    'collect' => ['item' => ['item'], 'location' => ['location', 'location_id']],
    'kill' => ['target' => ['target'], 'location' => ['location', 'location_id']],
    'investigate' => ['target' => ['target'], 'location' => ['location', 'location_id']],
    'interact' => ['target' => ['target'], 'location' => ['location', 'location_id']],
    'explore' => ['location' => ['location', 'location_id']],
    'escort' => ['destination' => ['destination', 'destination_id'], 'location' => ['location', 'location_id']],
    'composite' => [],
  ];

  /**
   * Checks an interact objective can require before it completes.
   *
   * request: a player's Request against the target must be granted.
   */
  public const REQUIRED_CHECKS = ['request'];

  private const DEFAULT_QUEST_METADATA = [
    'quest_type' => 'module_story',
    'level_min' => 1,
    'level_max' => 1,
    'estimated_duration_minutes' => 20,
    'rewards' => ['xp' => 60, 'gold' => 0, 'items' => []],
    'story_impact' => [
      'world_state_changes' => [],
      'faction_standing_changes' => [],
      'reputation_changes' => [],
    ],
  ];

  private const ALLOWED_QUEST_TYPES = ['module_story'];

  private const QUEST_METADATA_KEYS = [
    'quest_type',
    'level_min',
    'level_max',
    'estimated_duration_minutes',
    'tags',
    'prerequisites',
    'rewards',
    'story_impact',
    'gm_notes',
    'open_resolution',
  ];

  private const QUEST_DEFAULTS_KEYS = [
    'quest_type',
    'level_min',
    'level_max',
    'estimated_duration_minutes',
    'rewards',
    'story_impact',
  ];

  private const PREREQUISITE_KEYS = [
    'level_min',
    'level_max',
    'completed_quests',
    'reputation',
    'items',
  ];

  private const STORY_IMPACT_KEYS = [
    'world_state_changes',
    'faction_standing_changes',
    'reputation_changes',
  ];

  /** @var array<int, array<string, mixed>> */
  private array $warnings = [];

  public function __construct(
    private readonly ObjectiveTypeService $objectiveTypes,
    private readonly ?QuestDependencyProjectionService $dependencies = NULL,
  ) {}

  /**
   * Non-blocking findings emitted by the most recent record build.
   *
   * @return array<int, array<string, mixed>>
   */
  public function warnings(): array {
    return $this->warnings;
  }

  /**
   * Alias for the most recent build's non-blocking findings.
   *
   * @return array<int, array<string, mixed>>
   */
  public function lastWarnings(): array {
    return $this->warnings;
  }

  private function dependencies(): QuestDependencyProjectionService {
    return $this->dependencies ?? new QuestDependencyProjectionService();
  }

  /**
   * Objective rows grouped by the task they belong to, in row order.
   *
   * Rows without a task are not returned; they are reported as unlinked.
   *
   * @return array<string, array<int, array<string, mixed>>>
   */
  public static function rowsByTask(array $objective_rows): array {
    $by_task = [];
    foreach (array_values(array_filter($objective_rows, 'is_array')) as $row) {
      $task_id = trim((string) ($row['task_id'] ?? ''));
      if ($task_id !== '') {
        $by_task[$task_id][] = $row;
      }
    }
    return $by_task;
  }

  /**
   * One canonical objective from one draft objective row.
   */
  public function objective(array $row): array {
    $type = strtolower(trim((string) ($row['type'] ?? '')));
    $objective = [
      'objective_id' => trim((string) ($row['objective_id'] ?? '')),
      'type' => $type,
      'description' => trim((string) ($row['description'] ?? '')),
      'next_step' => trim((string) ($row['next_step'] ?? '')),
      'depends_on' => [],
    ];
    $location_id = trim((string) ($row['location_id'] ?? ''));
    foreach (self::DRAFT_TARGET_FIELDS[$type] ?? [] as $draft_field => $canonical_fields) {
      if ($location_id !== '' && in_array($draft_field, ['location', 'destination'], TRUE)) {
        continue;
      }
      $value = trim((string) ($row[$draft_field] ?? ''));
      if ($value !== '') {
        foreach ($canonical_fields as $canonical_field) {
          $objective[$canonical_field] = $value;
        }
      }
    }
    if ($location_id !== '') {
      $objective['location_id'] = $location_id;
    }
    $requires_check = trim((string) ($row['requires_check'] ?? ''));
    if ($requires_check !== '') {
      $objective['requires_check'] = $requires_check;
    }
    if ($type === 'explore' && trim((string) ($row['search_narration'] ?? '')) !== '') {
      $objective['search_narration'] = trim($row['search_narration']);
    }
    $target_label = trim((string) ($row['target_label'] ?? ''));
    if ($target_label !== '') {
      $objective['target_label'] = $target_label;
    }
    $target_aliases = array_values(array_unique(array_filter(array_map(
      static fn(mixed $alias): string => trim((string) $alias),
      (array) ($row['target_aliases'] ?? []),
    ), static fn(string $alias): bool => $alias !== '')));
    if ($target_aliases !== []) {
      $objective['target_aliases'] = $target_aliases;
    }
    $wayfinding_hint = trim((string) ($row['wayfinding_hint'] ?? ''));
    if ($wayfinding_hint !== '') {
      $objective['wayfinding_hint'] = $wayfinding_hint;
    }
    $definition = $this->objectiveTypes->getObjectiveTypeDefinition($type);
    if ($definition !== []) {
      $criteria = (array) ($definition['default_completion_criteria'] ?? []);
      $metric = trim((string) ($row['metric'] ?? ''));
      if ($metric !== '') {
        $criteria['metric'] = $metric;
      }
      if (isset($objective['search_narration'])) {
        $criteria['description'] = 'Use Search in the objective room to find the clue.';
      }
      if (($criteria['kind'] ?? '') === 'count') {
        $criteria['target_count'] = $row['required'] ?? NULL;
        $objective['target_count'] = $criteria['target_count'];
      }
      $objective['completion_criteria'] = $criteria;
    }
    $raw_children = $row['children'] ?? NULL;
    if (is_array($raw_children) && $raw_children !== []) {
      $children = [];
      foreach (array_values(array_filter($raw_children, 'is_array')) as $child_row) {
        $children[] = $this->objective($child_row);
      }
      if ($children !== []) {
        $objective['children'] = $children;
      }
    }
    return $objective;
  }

  /**
   * The objective phases of one task: its rows are required steps, in order.
   *
   * @return array<int, array<string, mixed>>
   */
  public function objectivePhases(array $task_rows): array {
    return [[
      'phase' => 1,
      'objectives' => array_map(fn(array $row): array => $this->objective($row), array_values($task_rows)),
    ]];
  }

  /**
   * Contract errors of one row that the canonical objective check cannot see.
   *
   * @return array<int, string>
   */
  public function rowErrors(array $row): array {
    $seen_ids = [];
    return $this->rowErrorsNode($row, [], $seen_ids);
  }

  /**
   * Contract errors across every objective row of one task.
   *
   * Child objective IDs share one ownership namespace across all top-level
   * rows of a task, including the top-level objective IDs themselves.
   *
   * @param array<int, mixed> $rows
   *
   * @return array<int, string>
   *   Contract errors.
   */
  public function taskRowErrors(array $rows): array {
    $seen_ids = [];
    $valid_rows = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $valid_rows[] = $row;
      $objective_id = trim((string) ($row['objective_id'] ?? ''));
      if ($objective_id !== '') {
        $seen_ids[$objective_id] = TRUE;
      }
    }
    $errors = [];
    foreach ($valid_rows as $row) {
      $errors = array_merge($errors, $this->rowErrorsNode($row, [], $seen_ids));
    }
    return array_values(array_unique($errors));
  }

  /**
   * Recursive contract errors for one draft objective row and its children.
   *
   * @param array<string, bool> $ancestor_ids
   * @param array<string, bool> $seen_ids
   *
   * @return array<int, string>
   *   Contract errors.
   */
  private function rowErrorsNode(array $row, array $ancestor_ids, array &$seen_ids): array {
    $errors = [];
    $objective_id = trim((string) ($row['objective_id'] ?? ''));
    $type = strtolower(trim((string) ($row['type'] ?? '')));
    $catalog_item = NULL;
    foreach ($this->objectiveTypes->getObjectiveTypeCatalog(TRUE) as $item) {
      $catalog_type = strtolower(trim((string) ($item['definition']['type'] ?? ($item['entry_key'] ?? ''))));
      if ($catalog_type === $type) {
        $catalog_item = $item;
        break;
      }
    }
    if ($catalog_item === NULL || !isset(self::DRAFT_TARGET_FIELDS[$type])) {
      $allowed = $this->objectiveTypes->getAuthoringObjectiveTypeSlugs();
      if ($type === '') {
        return ["Objective '{$objective_id}' has no type. Set type to one of: " . implode(', ', $allowed) . '.'];
      }
      if ($catalog_item !== NULL && $this->objectiveTypes->isObjectiveTypeDeprecated($type)) {
        return ["Objective '{$objective_id}' has type '{$type}', which is deprecated and cannot be used for new storyline rows. Allowed: " . implode(', ', $allowed) . '.'];
      }
      return ["Objective '{$objective_id}' has type '{$type}', which a storyline objective row cannot express. Allowed: " . implode(', ', $allowed) . '.'];
    }
    $definition = $this->objectiveTypes->getObjectiveTypeDefinition($type);
    if ($type !== 'explore' && trim((string) ($row['search_narration'] ?? '')) !== '') {
      $errors[] = "Objective '{$objective_id}' sets search_narration, which only an explore objective uses.";
    }
    if ($definition === []) {
      throw new \LogicException('storyline_objective_type_registry_missing:' . $type);
    }
    $type_kind = (string) ($definition['default_completion_criteria']['kind'] ?? '');
    $kind = strtolower(trim((string) ($row['kind'] ?? '')));
    if ($kind !== '' && $kind !== $type_kind) {
      $errors[] = "Objective '{$objective_id}' has kind '{$kind}', but type '{$type}' completes by '{$type_kind}'. Remove kind or set it to '{$type_kind}'.";
    }
    $required = $row['required'] ?? NULL;
    if ($type_kind === 'count' && (!is_numeric($required) || (int) $required < 1)) {
      $errors[] = "Objective '{$objective_id}' has type '{$type}', which counts progress. Set required to the number needed, 1 or more.";
    }
    if ($type_kind !== 'count' && $required !== NULL && $required !== '' && !in_array($required, [TRUE, 'true', '1', 1], TRUE)) {
      $errors[] = "Objective '{$objective_id}' has type '{$type}', which completes when achieved. Remove required; every objective row is a required step.";
    }
    $requires_check = trim((string) ($row['requires_check'] ?? ''));
    if ($requires_check !== '' && !in_array($requires_check, self::REQUIRED_CHECKS, TRUE)) {
      $errors[] = "Objective '{$objective_id}' has requires_check '{$requires_check}'. Allowed: " . implode(', ', self::REQUIRED_CHECKS) . '.';
    }
    elseif ($requires_check !== '' && $type !== 'interact') {
      $errors[] = "Objective '{$objective_id}' has type '{$type}' but sets requires_check, which only an interact objective uses.";
    }
    elseif ($requires_check !== '' && trim((string) ($row['target'] ?? '')) === '') {
      $errors[] = "Objective '{$objective_id}' requires a successful {$requires_check} but names no target. Set target to the actor who must agree.";
    }
    foreach (array_keys(self::DRAFT_TARGET_FIELDS) as $other_type) {
      foreach (array_keys(self::DRAFT_TARGET_FIELDS[$other_type]) as $draft_field) {
        if (!isset(self::DRAFT_TARGET_FIELDS[$type][$draft_field]) && trim((string) ($row[$draft_field] ?? '')) !== '') {
          $allowed_fields = array_keys(self::DRAFT_TARGET_FIELDS[$type]);
          $message = "Objective '{$objective_id}' has type '{$type}' but sets '{$draft_field}', which that type does not use.";
          if ($allowed_fields !== []) {
            $message .= " Use '" . implode("', '", $allowed_fields) . "'.";
          }
          $errors[] = $message;
        }
      }
    }
    $raw_children = $row['children'] ?? NULL;
    $children_present = $raw_children !== NULL && $raw_children !== '' && $raw_children !== [];
    if ($type === 'composite' && (!is_array($raw_children) || $raw_children === [])) {
      $errors[] = "Objective '{$objective_id}' has type 'composite' and requires at least one child objective.";
    }
    elseif ($children_present && $type !== 'composite' && $type !== 'escort') {
      $errors[] = "Objective '{$objective_id}' has type '{$type}', which does not support children.";
    }
    elseif ($children_present) {
      if (!is_array($raw_children)) {
        $errors[] = "Objective '{$objective_id}' children must be a list of child objective objects.";
      }
      else {
        $child_ancestors = $ancestor_ids;
        if ($objective_id !== '') {
          $child_ancestors[$objective_id] = TRUE;
        }
        foreach ($raw_children as $child_row) {
          if (!is_array($child_row)) {
            $errors[] = "Objective '{$objective_id}' child objective must be an object.";
            continue;
          }
          $child_id = trim((string) ($child_row['objective_id'] ?? ''));
          if ($child_id !== '') {
            if (isset($child_ancestors[$child_id])) {
              $errors[] = "Objective '{$objective_id}' has cyclic child ownership for objective '{$child_id}'.";
            }
            elseif (isset($seen_ids[$child_id])) {
              $errors[] = "Objective '{$objective_id}' has duplicate child objective_id '{$child_id}'.";
            }
            $seen_ids[$child_id] = TRUE;
          }
          $errors = array_merge($errors, $this->rowErrorsNode($child_row, $child_ancestors, $seen_ids));
        }
      }
    }
    return array_values(array_unique($errors));
  }

  /**
   * Whether a row names a type a storyline objective row can express.
   */
  public static function hasExpressibleType(array $row): bool {
    return isset(self::DRAFT_TARGET_FIELDS[strtolower(trim((string) ($row['type'] ?? '')))]);
  }

  /**
   * The canonical quest template ID one draft task is published under.
   *
   * Derived from the storyline template ID and the raw draft task identity,
   * never from display text. The hash suffix keeps IDs unique across
   * storylines even when sanitization or truncation would collide.
   */
  public static function scopedQuestId(string $storyline_id, string $task_id): string {
    $storyline_id = trim($storyline_id);
    $task_id = trim($task_id);
    if ($storyline_id === '' || $task_id === '') {
      throw new \InvalidArgumentException('storyline_quest_record_identity_required');
    }
    $storyline_part = self::sanitizeIdentityPart($storyline_id);
    $task_part = self::sanitizeIdentityPart($task_id);
    $base = ($storyline_part === '' ? 'storyline' : $storyline_part)
      . '-'
      . ($task_part === '' ? 'quest' : $task_part);
    $hash = substr(hash('sha256', $storyline_id . "\0" . $task_id), 0, 8);
    $max_base = 100 - 1 - strlen($hash);
    if (strlen($base) > $max_base) {
      $base = rtrim(substr($base, 0, $max_base), '-');
      if ($base === '') {
        $base = 'quest';
      }
    }
    return $base . '-' . $hash;
  }

  private static function sanitizeIdentityPart(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '-';
    return trim($value, '-');
  }

  /**
   * The quest record one task is published as.
   *
   * @param array $task
   *   The draft task row.
   * @param array $task_rows
   *   The task's objective rows, in order. Must not be empty.
   * @param array $payload
   *   The draft payload the task belongs to.
   * @param string $storyline_id
   *   The published storyline's template ID.
   */
  public function questRecord(array $task, array $task_rows, array $payload, string $storyline_id): array {
    $task_id = trim((string) ($task['task_id'] ?? ''));
    if ($task_id === '' || $storyline_id === '') {
      throw new \InvalidArgumentException('storyline_quest_record_identity_required');
    }
    if ($task_rows === []) {
      throw new \DomainException('storyline_quest_record_objective_required:' . $task_id);
    }
    $goal = trim((string) (is_array($task['goal'] ?? NULL)
      ? ($task['goal']['text'] ?? '')
      : ($task['goal_text'] ?? '')));
    $name = $goal !== '' ? $goal : ucfirst(trim(str_replace(['-', '_'], ' ', $task_id)));
    $description = $goal !== ''
      ? $goal
      : implode(' ', array_filter(array_map(static fn(array $row): string => trim((string) ($row['description'] ?? '')), $task_rows)));
    $this->warnings = [];
    $process_flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $raw_defaults = $process_flow['quest_defaults'] ?? [];
    $raw_metadata = $task['quest_metadata'] ?? [];
    if ($raw_defaults !== NULL && !is_array($raw_defaults)) {
      $this->invalidMetadata($task_id, 'quest_defaults');
    }
    if ($raw_metadata !== NULL && !is_array($raw_metadata)) {
      $this->invalidMetadata($task_id, 'quest_metadata');
    }
    $raw_defaults = $raw_defaults ?? [];
    $raw_metadata = $raw_metadata ?? [];
    if ($raw_defaults === [] && $raw_metadata === []) {
      $this->warnings[] = [
        'code' => 'quest_metadata_default_used',
        'severity' => 'error',
        'task_id' => $task_id,
        'path' => 'process_flow.tasks.quest_metadata',
        'message' => "Task '{$task_id}' needs quest metadata. Set a quest type, level range, duration, and rewards/prerequisites/story impact as applicable; use quest_defaults or task.quest_metadata.",
      ];
    }
    $metadata = $this->resolveQuestMetadata($task_id, $raw_metadata, $raw_defaults, $payload);
    $chapter_id = trim((string) ($task['chapter_id'] ?? ''));
    $scene_id = trim((string) ($task['scene_id'] ?? ''));
    $entry_actor_id = trim((string) ($payload['entry_actor_id'] ?? ''));
    $entry_location_id = trim((string) ($payload['entry_location_id'] ?? ''));
    $tags = array_values(array_unique(array_filter(array_merge(
      ['module', $storyline_id, $chapter_id, $scene_id],
      $metadata['tags'],
    ), static fn(mixed $tag): bool => is_string($tag) && $tag !== '')));
    $gm_notes = array_key_exists('gm_notes', $task)
      ? (is_string($task['gm_notes']) ? $task['gm_notes'] : '')
      : $metadata['gm_notes'];

    return [
      'template_id' => self::scopedQuestId($storyline_id, $task_id),
      'version' => '1.0.0',
      'name' => mb_substr($name, 0, 255),
      'description' => $description,
      'quest_type' => $metadata['quest_type'],
      'level_min' => $metadata['level_min'],
      'level_max' => $metadata['level_max'],
      'prerequisites' => $this->buildPrerequisites($task_id, $metadata['prerequisites'], $payload, $storyline_id),
      'estimated_duration_minutes' => $metadata['estimated_duration_minutes'],
      'tags' => $tags,
      'storyline_template_id' => $storyline_id,
      'entry_point_actor_id' => $entry_actor_id !== '' ? $entry_actor_id : NULL,
      'entry_point_location_id' => $entry_location_id !== '' ? $entry_location_id : NULL,
      'objectives_schema' => $this->objectivePhases($task_rows),
      'rewards_schema' => $this->buildRewards($task_id, $metadata['rewards'], $payload),
      'story_impact' => [
        'storyline_id' => $storyline_id,
        'chapter_id' => $chapter_id,
        'scene_id' => $scene_id,
      ] + $metadata['story_impact'],
      'gm_notes' => $gm_notes,
    ];
  }

  /**
   * Resolves authored quest defaults and per-task overrides against the seed.
   *
   * @return array<string, mixed>
   */
  private function resolveQuestMetadata(string $task_id, array $metadata, array $defaults, array $payload): array {
    foreach (array_keys($defaults) as $key) {
      if (!in_array($key, self::QUEST_DEFAULTS_KEYS, TRUE)) {
        $this->invalidMetadata($task_id, 'quest_defaults.' . $key);
      }
    }
    foreach (array_keys($metadata) as $key) {
      if (!in_array($key, self::QUEST_METADATA_KEYS, TRUE)) {
        $this->invalidMetadata($task_id, 'quest_metadata.' . $key);
      }
    }

    $started = [
      'quest_type' => self::DEFAULT_QUEST_METADATA['quest_type'],
      'level_min' => self::DEFAULT_QUEST_METADATA['level_min'],
      'level_max' => self::DEFAULT_QUEST_METADATA['level_max'],
      'estimated_duration_minutes' => self::DEFAULT_QUEST_METADATA['estimated_duration_minutes'],
      'rewards' => self::DEFAULT_QUEST_METADATA['rewards'],
      'story_impact' => self::DEFAULT_QUEST_METADATA['story_impact'],
    ];
    $resolved = $this->overlayMetadataValues($started, $defaults, $task_id, 'quest_defaults', $payload);
    $overrides = $metadata;
    $gm_notes = '';
    if (array_key_exists('gm_notes', $overrides)) {
      if (!is_string($overrides['gm_notes'])) {
        $this->invalidMetadata($task_id, 'quest_metadata.gm_notes');
      }
      $gm_notes = $overrides['gm_notes'];
      unset($overrides['gm_notes']);
    }
    unset($overrides['open_resolution']);
    $tags = $this->normalizeTags($task_id, $overrides['tags'] ?? []);
    unset($overrides['tags']);
    $prerequisites = $overrides['prerequisites'] ?? [];
    if ($prerequisites === NULL) {
      $prerequisites = [];
    }
    if (!is_array($prerequisites)) {
      $this->invalidMetadata($task_id, 'quest_metadata.prerequisites');
    }
    unset($overrides['prerequisites']);
    $resolved = $this->overlayMetadataValues($resolved, $overrides, $task_id, 'quest_metadata', $payload);
    $resolved['tags'] = $tags;
    $resolved['prerequisites'] = $this->normalizePrerequisites($task_id, $prerequisites, $payload);
    $resolved['gm_notes'] = $gm_notes;
    return $resolved;
  }

  /**
   * Overlays validated metadata values on a resolved base.
   *
   * @return array<string, mixed>
   */
  private function overlayMetadataValues(array $base, array $values, string $task_id, string $context, array $payload): array {
    if (array_key_exists('quest_type', $values)) {
      $base['quest_type'] = $this->normalizeQuestType($task_id, $values['quest_type'], $context . '.quest_type');
    }
    if (array_key_exists('level_min', $values)) {
      $base['level_min'] = $this->normalizeLevel($task_id, $values['level_min'], $context . '.level_min');
    }
    if (array_key_exists('level_max', $values)) {
      $base['level_max'] = $this->normalizeLevel($task_id, $values['level_max'], $context . '.level_max');
    }
    if ($base['level_min'] > $base['level_max']) {
      $this->invalidMetadata($task_id, $context . '.level_min');
    }
    if (array_key_exists('estimated_duration_minutes', $values)) {
      $duration = $values['estimated_duration_minutes'];
      if (!is_int($duration) || $duration < 1) {
        $this->invalidMetadata($task_id, $context . '.estimated_duration_minutes');
      }
      $base['estimated_duration_minutes'] = $duration;
    }
    if (array_key_exists('rewards', $values)) {
      if (!is_array($values['rewards'])) {
        $this->invalidMetadata($task_id, $context . '.rewards');
      }
      $base['rewards'] = array_replace($base['rewards'], $this->normalizeRewards($task_id, $values['rewards'], $context . '.rewards', $payload));
    }
    if (array_key_exists('story_impact', $values)) {
      if (!is_array($values['story_impact'])) {
        $this->invalidMetadata($task_id, $context . '.story_impact');
      }
      $impact = $this->normalizeStoryImpact($task_id, $values['story_impact'], $context . '.story_impact', $payload);
      $base['story_impact'] = array_replace($base['story_impact'], $impact);
    }
    return $base;
  }

  private function normalizeQuestType(string $task_id, mixed $value, string $path): string {
    if (!is_string($value) || !in_array(trim($value), self::ALLOWED_QUEST_TYPES, TRUE)) {
      $this->invalidMetadata($task_id, $path);
    }
    return trim($value);
  }

  private function normalizeLevel(string $task_id, mixed $value, string $path): int {
    if (!is_int($value) || $value < 1 || $value > 20) {
      $this->invalidMetadata($task_id, $path);
    }
    return $value;
  }

  /**
   * @return array<int, string>
   */
  private function normalizeTags(string $task_id, mixed $value): array {
    if (!is_array($value) || !array_is_list($value)) {
      $this->invalidMetadata($task_id, 'quest_metadata.tags');
    }
    $tags = [];
    foreach ($value as $tag) {
      if (!is_string($tag) || trim($tag) === '') {
        $this->invalidMetadata($task_id, 'quest_metadata.tags');
      }
      $tags[] = trim($tag);
    }
    return array_values(array_unique($tags));
  }

  /**
   * Validates authored prerequisite shapes and item references.
   *
   * @return array<string, mixed>
   */
  private function normalizePrerequisites(string $task_id, array $prerequisites, array $payload): array {
    foreach (array_keys($prerequisites) as $key) {
      if (!in_array($key, self::PREREQUISITE_KEYS, TRUE)) {
        $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.' . $key);
      }
    }
    $normalized = [];
    foreach (['level_min', 'level_max'] as $level_key) {
      if (array_key_exists($level_key, $prerequisites)) {
        $normalized[$level_key] = $this->normalizeLevel($task_id, $prerequisites[$level_key], 'quest_metadata.prerequisites.' . $level_key);
      }
    }
    if (isset($normalized['level_min'], $normalized['level_max']) && $normalized['level_min'] > $normalized['level_max']) {
      $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.level_min');
    }
    if (array_key_exists('completed_quests', $prerequisites)) {
      $completed = $prerequisites['completed_quests'];
      if (!is_array($completed) || !array_is_list($completed)) {
        $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.completed_quests');
      }
      $ids = [];
      foreach ($completed as $id) {
        if (!is_string($id) || trim($id) === '') {
          $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.completed_quests');
        }
        $ids[] = trim($id);
      }
      if ($ids !== []) {
        $normalized['completed_quests'] = array_values(array_unique($ids));
      }
    }
    if (array_key_exists('reputation', $prerequisites)) {
      $rows = $prerequisites['reputation'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.reputation');
      }
      $normalized_rows = [];
      foreach ($rows as $row) {
        if (!is_array($row) || array_diff(array_keys($row), ['institution', 'minimum']) !== []
          || !array_key_exists('institution', $row) || !array_key_exists('minimum', $row)) {
          $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.reputation');
        }
        $institution = $row['institution'];
        if (!is_string($institution) || trim($institution) === '' || !is_int($row['minimum'])) {
          $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.reputation');
        }
        $normalized_rows[] = ['institution' => trim($institution), 'minimum' => $row['minimum']];
      }
      if ($normalized_rows !== []) {
        $normalized['reputation'] = $normalized_rows;
      }
    }
    if (array_key_exists('items', $prerequisites)) {
      $rows = $prerequisites['items'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.items');
      }
      $known_items = $this->draftItemIds($payload);
      $normalized_rows = [];
      foreach ($rows as $row) {
        if (!is_array($row) || array_diff(array_keys($row), ['item_id', 'quantity']) !== []
          || !array_key_exists('item_id', $row) || !array_key_exists('quantity', $row)) {
          $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.items');
        }
        $item_id = $row['item_id'];
        if (!is_string($item_id) || trim($item_id) === '' || !is_int($row['quantity']) || $row['quantity'] < 1) {
          $this->invalidMetadata($task_id, 'quest_metadata.prerequisites.items');
        }
        $item_id = trim($item_id);
        if (!isset($known_items[$item_id])) {
          throw new \DomainException('prerequisite_item_unknown:' . $task_id . ':' . $item_id);
        }
        $normalized_rows[] = ['item_id' => $item_id, 'quantity' => $row['quantity']];
      }
      if ($normalized_rows !== []) {
        $normalized['items'] = $normalized_rows;
      }
    }
    return $normalized;
  }

  /**
   * Normalizes the keys of an authored rewards object.
   *
   * @return array<string, mixed>
   */
  private function normalizeRewards(string $task_id, array $rewards, string $context, array $payload): array {
    foreach (array_keys($rewards) as $key) {
      if (!in_array($key, ['xp', 'gold', 'items', 'reputation'], TRUE)) {
        $this->invalidMetadata($task_id, $context . '.' . $key);
      }
    }
    $normalized = [];
    foreach (['xp', 'gold'] as $key) {
      if (array_key_exists($key, $rewards)) {
        if (!is_int($rewards[$key]) || $rewards[$key] < 0) {
          $this->invalidMetadata($task_id, $context . '.' . $key);
        }
        $normalized[$key] = $rewards[$key];
      }
    }
    if (array_key_exists('items', $rewards)) {
      $rows = $rewards['items'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->invalidMetadata($task_id, $context . '.items');
      }
      $known_items = $this->draftItemIds($payload);
      $normalized_rows = [];
      foreach ($rows as $row) {
        if (!is_array($row) || array_diff(array_keys($row), ['item_id', 'quantity']) !== []
          || !array_key_exists('item_id', $row)) {
          $this->invalidMetadata($task_id, $context . '.items');
        }
        $item_id = $row['item_id'];
        $quantity = $row['quantity'] ?? 1;
        if (!is_string($item_id) || trim($item_id) === '' || !is_int($quantity) || $quantity < 1) {
          $this->invalidMetadata($task_id, $context . '.items');
        }
        $item_id = trim($item_id);
        if (!isset($known_items[$item_id])) {
          throw new \DomainException('reward_item_spec_missing:' . $task_id . ':' . $item_id . ':create');
        }
        $normalized_rows[] = ['item_id' => $item_id, 'quantity' => $quantity];
      }
      $normalized['items'] = $normalized_rows;
    }
    if (array_key_exists('reputation', $rewards)) {
      $rows = $rewards['reputation'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->invalidMetadata($task_id, $context . '.reputation');
      }
      $normalized_rows = [];
      foreach ($rows as $row) {
        if (!is_array($row) || array_diff(array_keys($row), ['institution', 'amount']) !== []
          || !array_key_exists('institution', $row) || !array_key_exists('amount', $row)) {
          $this->invalidMetadata($task_id, $context . '.reputation');
        }
        $institution = $row['institution'];
        if (!is_string($institution) || trim($institution) === '' || !is_int($row['amount']) || $row['amount'] === 0) {
          $this->invalidMetadata($task_id, $context . '.reputation');
        }
        $normalized_rows[] = ['institution' => trim($institution), 'amount' => $row['amount']];
      }
      $normalized['reputation'] = $normalized_rows;
    }
    return $normalized;
  }

  /**
   * @return array<string, mixed>
   */
  private function buildPrerequisites(string $task_id, array $prerequisites, array $payload, string $storyline_id): array {
    $projected = $this->dependencies()->questPrerequisites($payload, $task_id, $storyline_id);
    $derived_completed = is_array($projected['completed_quests'] ?? NULL) ? $projected['completed_quests'] : [];
    $authored_completed = $prerequisites['completed_quests'] ?? [];
    $completed = array_values(array_unique(array_merge($authored_completed, $derived_completed)));
    if ($completed !== []) {
      $prerequisites['completed_quests'] = $completed;
    }
    else {
      unset($prerequisites['completed_quests']);
    }
    return $prerequisites;
  }

  /**
   * @return array<string, mixed>
   */
  private function buildRewards(string $task_id, array $rewards, array $payload): array {
    $projected = $this->dependencies()->questRewards($payload, $task_id);
    $items = [];
    foreach ((array) ($projected['items'] ?? []) as $item) {
      if (is_string($item) && trim($item) !== '') {
        $item = ['item_id' => trim($item), 'quantity' => 1];
      }
      if (!is_array($item) || !is_string($item['item_id'] ?? NULL) || trim($item['item_id']) === '') {
        continue;
      }
      $item_id = trim($item['item_id']);
      $items[$item_id] = [
        'item_id' => $item_id,
        'quantity' => is_int($item['quantity'] ?? NULL) && $item['quantity'] >= 1 ? $item['quantity'] : 1,
      ];
    }
    foreach ((array) ($rewards['items'] ?? []) as $item) {
      $item_id = $item['item_id'];
      $items[$item_id] = ['item_id' => $item_id, 'quantity' => $item['quantity']];
    }
    $resolved = [
      'xp' => $rewards['xp'] ?? self::DEFAULT_QUEST_METADATA['rewards']['xp'],
      'gold' => $rewards['gold'] ?? self::DEFAULT_QUEST_METADATA['rewards']['gold'],
      'items' => array_values($items),
    ];
    if (array_key_exists('reputation', $rewards)) {
      $resolved['reputation'] = $rewards['reputation'];
    }
    return $resolved;
  }

  /**
   * @return array<int, string>
   */
  private function draftItemIds(array $payload): array {
    $ids = [];
    $this->collectIdsInto($ids, $payload['objects']['items']['generation_specs'] ?? [], ['item_id', 'id']);
    $this->collectIdsInto($ids, $payload['objects']['items'] ?? [], ['item_id', 'id']);
    return array_fill_keys($ids, TRUE);
  }

  /**
   * @param array<int, string> $ids
   */
  private function collectIdsInto(array &$ids, mixed $node, array $keys): void {
    if (!is_array($node)) {
      return;
    }
    $specs = [];
    if (isset($node['generation_specs']) && is_array($node['generation_specs'])) {
      $specs = $node['generation_specs'];
    }
    elseif (array_is_list($node)) {
      $specs = $node;
    }
    elseif (array_intersect($keys, array_keys($node)) !== []) {
      $specs = [$node];
    }
    foreach ($specs as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      foreach ($keys as $key) {
        if (isset($spec[$key]) && is_string($spec[$key]) && trim($spec[$key]) !== '') {
          $ids[] = trim($spec[$key]);
        }
      }
    }
  }

  /**
   * Validates story impact keys and references to draft entities.
   *
   * @return array<string, array<int, mixed>>
   */
  private function normalizeStoryImpact(string $task_id, array $impact, string $context, array $payload): array {
    foreach (array_keys($impact) as $key) {
      if (!in_array($key, self::STORY_IMPACT_KEYS, TRUE)) {
        $this->invalidMetadata($task_id, $context . '.' . $key);
      }
    }
    $targets = $this->storyImpactTargets($payload);
    $normalized = [];
    foreach (self::STORY_IMPACT_KEYS as $key) {
      if (!array_key_exists($key, $impact)) {
        continue;
      }
      $rows = $impact[$key];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->invalidMetadata($task_id, $context . '.' . $key);
      }
      foreach ($rows as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $this->validateStoryImpactRow($task_id, $row, $targets, $context . '.' . $key . '.' . $index);
      }
      $normalized[$key] = $rows;
    }
    return $normalized;
  }

  /**
   * @return array<string, array<string, bool>>
   */
  private function storyImpactTargets(array $payload): array {
    $actors = [];
    $institutions = [];
    $factions = [];
    $this->collectIdsInto($actors, $payload['objects']['actors'] ?? [], ['actor_id', 'contact_id', 'display_name']);
    $this->collectIdsInto($institutions, $payload['objects']['institutions'] ?? [], ['institution_id', 'name']);
    $this->collectIdsInto($institutions, $payload['institutions'] ?? [], ['institution_id', 'name']);
    $this->collectIdsInto($factions, $payload['objects']['factions'] ?? [], ['faction_id', 'id', 'name']);
    $this->collectIdsInto($factions, $payload['factions'] ?? [], ['faction_id', 'id', 'name']);
    $actor_rows = $payload['objects']['actors']['generation_specs'] ?? $payload['objects']['actors'] ?? [];
    if (is_array($actor_rows) && isset($actor_rows['generation_specs'])) {
      $actor_rows = $actor_rows['generation_specs'];
    }
    if (is_array($actor_rows) && !array_is_list($actor_rows)) {
      $actor_rows = [$actor_rows];
    }
    foreach ((array) $actor_rows as $actor) {
      if (!is_array($actor)) {
        continue;
      }
      foreach (['faction_id', 'faction'] as $key) {
        if (isset($actor[$key]) && is_string($actor[$key]) && trim($actor[$key]) !== '') {
          $factions[] = trim($actor[$key]);
        }
      }
      foreach ((array) ($actor['affiliations'] ?? []) as $affiliation) {
        if (is_string($affiliation) && trim($affiliation) !== '') {
          $factions[] = trim($affiliation);
        }
        elseif (is_array($affiliation)) {
          $this->collectIdsInto($factions, $affiliation, ['faction_id', 'faction', 'id', 'name']);
        }
      }
    }
    return [
      'actor' => array_fill_keys(array_values(array_unique($actors)), TRUE),
      'institution' => array_fill_keys(array_values(array_unique($institutions)), TRUE),
      'faction' => array_fill_keys(array_values(array_unique($factions)), TRUE),
    ];
  }

  /**
   * @param array<string, array<string, bool>> $targets
   */
  private function validateStoryImpactRow(string $task_id, array $row, array $targets, string $path): void {
    $refs = [
      'actor' => ['actor_id', 'actor', 'actor_ref', 'target_actor', 'target_actor_id'],
      'faction' => ['faction_id', 'faction', 'faction_ref', 'target_faction', 'target_faction_id'],
      'institution' => ['institution_id', 'institution', 'institution_ref', 'target_institution', 'target_institution_id'],
    ];
    foreach ($refs as $type => $keys) {
      foreach ($keys as $key) {
        if (!array_key_exists($key, $row)) {
          continue;
        }
        $values = is_array($row[$key]) ? $row[$key] : [$row[$key]];
        foreach ($values as $value) {
          if (!is_string($value) || trim($value) === '') {
            continue;
          }
          $value = trim($value);
          if (!isset($targets[$type][$value])) {
            throw new \DomainException('story_impact_target_unknown:' . $task_id . ':' . $path . '.' . $key . ':' . $value);
          }
        }
      }
    }
    if (isset($row['target_type'], $row['target_id']) && is_string($row['target_type']) && is_string($row['target_id'])) {
      $type = strtolower(trim($row['target_type']));
      if (isset($targets[$type]) && !isset($targets[$type][trim($row['target_id'])])) {
        throw new \DomainException('story_impact_target_unknown:' . $task_id . ':' . $path . '.target_id:' . trim($row['target_id']));
      }
    }
  }

  private function invalidMetadata(string $task_id, string $path): never {
    throw new \DomainException('quest_metadata_invalid:' . $task_id . ':' . $path);
  }

}
