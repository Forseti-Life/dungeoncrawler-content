<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-035a validator for quest task, objective, and prerequisite bindings.
 *
 * Consumes a quest/task draft plus a DG-033 ReceiptObjectBindingIndex and
 * validates district, dungeon, room, actor, and item target references,
 * objective completion criteria, nested objective structure, and task quest
 * prerequisites. It only returns data: it never generates, publishes, mutates
 * storage, or invokes a model. Referenced identifiers that the binding index
 * does not expose (missing or ambiguous) are returned explicitly in the
 * "unresolved" list instead of being invented or silently dropped.
 *
 * Shape violations in the index or draft container throw InvalidArgumentException
 * with stable codes; semantic row findings are collected deterministically in
 * the result's "issues" list.
 */
final class QuestTaskObjectiveBindingValidator {

  public const SCHEMA_VERSION = 'quest-task-objective-binding-validator-v1';

  public const STATUS_READY = 'ready';
  public const STATUS_UNRESOLVED = 'unresolved';
  public const STATUS_INVALID = 'invalid';

  public const OBJECTIVE_TYPES = [
    'collect',
    'kill',
    'investigate',
    'interact',
    'explore',
    'escort',
    'composite',
  ];

  public const COMPLETION_KINDS = ['count', 'flag', 'all_children'];

  private const REQUIRED_CHECKS = ['request'];

  private const TYPE_DEFAULT_COMPLETION_KIND = [
    'collect' => 'count',
    'kill' => 'count',
    'investigate' => 'count',
    'interact' => 'flag',
    'explore' => 'flag',
    'escort' => 'flag',
    'composite' => 'all_children',
  ];

  private const LOCATION_TYPES = [
    ReceiptObjectBindingIndex::TYPE_ROOM,
    ReceiptObjectBindingIndex::TYPE_DUNGEON,
    ReceiptObjectBindingIndex::TYPE_DISTRICT,
  ];

  private const GENERIC_TARGET_TYPES = [
    ReceiptObjectBindingIndex::TYPE_ACTOR,
    ReceiptObjectBindingIndex::TYPE_ITEM,
    ReceiptObjectBindingIndex::TYPE_ROOM,
    ReceiptObjectBindingIndex::TYPE_DUNGEON,
    ReceiptObjectBindingIndex::TYPE_DISTRICT,
  ];

  private const TARGET_FIELDS = [
    'collect' => [
      'item' => [ReceiptObjectBindingIndex::TYPE_ITEM],
      'location' => self::LOCATION_TYPES,
    ],
    'kill' => [
      'target' => [ReceiptObjectBindingIndex::TYPE_ACTOR],
      'location' => self::LOCATION_TYPES,
    ],
    'investigate' => [
      'target' => self::GENERIC_TARGET_TYPES,
      'location' => self::LOCATION_TYPES,
    ],
    'interact' => [
      'target' => self::GENERIC_TARGET_TYPES,
    ],
    'explore' => [
      'location' => self::LOCATION_TYPES,
    ],
    'escort' => [
      'destination' => self::LOCATION_TYPES,
      'target' => self::GENERIC_TARGET_TYPES,
      'npc_id' => [ReceiptObjectBindingIndex::TYPE_ACTOR],
      'npc_ref' => [ReceiptObjectBindingIndex::TYPE_ACTOR],
    ],
    'composite' => [],
  ];

  private const REQUIRED_TARGETS = [
    'collect' => ['item'],
    'kill' => ['target'],
    'investigate' => ['target'],
    'interact' => ['target'],
    'explore' => ['location'],
    'escort' => ['destination'],
    'composite' => [],
  ];

  private const FIELD_ALIASES = [
    'location' => ['location_id', 'location'],
    'destination' => ['destination_id', 'destination'],
  ];

  private const ALL_TARGET_FIELDS = [
    'item' => 'item',
    'target' => 'target',
    'location' => 'location',
    'location_id' => 'location',
    'destination' => 'destination',
    'destination_id' => 'destination',
    'npc_id' => 'npc_id',
    'npc_ref' => 'npc_ref',
  ];

  private const PREREQUISITE_KEYS = [
    'level_min',
    'level_max',
    'completed_quests',
    'reputation',
    'items',
  ];

  private const COMPLETION_CRITERIA_KEYS = [
    'kind',
    'metric',
    'description',
    'target_count',
    'required_value',
  ];

  /**
   * Validates a quest task draft against a receipt binding index.
   *
   * Supported draft shapes:
   * - process_flow.tasks plus process_flow.quest_defaults and a flat
   *   "objectives" row list keyed by task_id.
   * - tasks as a list of task rows, optionally with inline task.objectives.
   * - A single quest record with objectives_schema (phase groups accepted).
   * - A single task with task_id/quest_metadata/objectives or one objective
   *   row carrying objective_id.
   *
   * @param array<string,mixed> $draft
   *   Quest or task draft.
   * @param array<string,mixed> $index
   *   ReceiptObjectBindingIndex::build() output.
   *
   * @return array<string,mixed>
   *   Deterministic validation result with status, counts, explicit
   *   unresolved references, issues, resolved bindings, source, and evidence.
   */
  public function validate(array $draft, array $index): array {
    $this->assertIndex($index);
    if ($draft === []) {
      throw new \InvalidArgumentException('quest_task_draft_invalid');
    }

    $normalized = $this->normalizeDraft($draft);
    $tasks = $normalized['tasks'];
    $task_ids = [];
    foreach ($tasks as $task) {
      $task_ids[$task['task_id']] = TRUE;
    }

    $context = [
      'issues' => [],
      'unresolved' => [],
      'resolved' => [],
      'seen_objective_ids' => [],
      'objective_count' => 0,
      'task_ids' => $task_ids,
      'draft_items' => $normalized['draft_items'],
      'has_draft_items' => $normalized['has_draft_items'],
    ];

    foreach ($tasks as $task) {
      $task_id = $task['task_id'];
      $this->validatePrerequisites($task['prerequisites'], $task_id, $index, $context);
      $this->validateObjectiveList($task['objectives'], $task_id, $index, $context, [], 'tasks.' . $task_id . '.objectives');
    }

    if ($context['issues'] !== []) {
      $status = self::STATUS_INVALID;
    }
    elseif ($context['unresolved'] !== []) {
      $status = self::STATUS_UNRESOLVED;
    }
    else {
      $status = self::STATUS_READY;
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'status' => $status,
      'task_count' => count($tasks),
      'objective_count' => $context['objective_count'],
      'unresolved' => $context['unresolved'],
      'issues' => $context['issues'],
      'resolved' => $context['resolved'],
      'source' => [
        'schema_version' => $index['schema_version'],
        'basis' => $index['basis'],
        'receipt_id' => $index['receipt_id'] ?? NULL,
        'district_id' => $index['district_id'],
      ],
      'evidence' => [
        'pure_validator' => TRUE,
        'generation_invoked' => FALSE,
        'published' => FALSE,
        'database_mutated' => FALSE,
        'model_invoked' => FALSE,
      ],
    ];
  }

  /**
   * Validates the binding index document shape.
   *
   * @param array<string,mixed> $index
   *   Candidate binding index.
   */
  private function assertIndex(array $index): void {
    if (
      ($index['schema_version'] ?? NULL) !== ReceiptObjectBindingIndex::SCHEMA_VERSION
      || ($index['basis'] ?? NULL) !== ReceiptObjectBindingIndex::BASIS
      || !isset($index['district_id'])
      || !is_string($index['district_id'])
      || trim($index['district_id']) === ''
      || !isset($index['bindings'])
      || !is_array($index['bindings'])
    ) {
      throw new \InvalidArgumentException('quest_task_binding_index_invalid');
    }
    foreach (ReceiptObjectBindingIndex::TYPES as $type) {
      if (!isset($index['bindings'][$type]) || !is_array($index['bindings'][$type])) {
        throw new \InvalidArgumentException('quest_task_binding_index_invalid:' . $type);
      }
    }
  }

  /**
   * Normalizes supported draft shapes into task rows with objective lists.
   *
   * @param array<string,mixed> $draft
   *   Quest or task draft.
   *
   * @return array{tasks:array<int,array{task_id:string,prerequisites:mixed,objectives:array<int,mixed>}>,draft_items:array<string,bool>,has_draft_items:bool}
   *   Normalized draft data.
   */
  private function normalizeDraft(array $draft): array {
    $objects = $this->arrayValue($draft, 'objects');
    $has_draft_items = array_key_exists('items', $objects);
    $draft_items = $this->draftItemIds($draft);

    $task_rows = NULL;
    if (isset($draft['process_flow']) && is_array($draft['process_flow']) && array_key_exists('tasks', $draft['process_flow'])) {
      $task_rows = $draft['process_flow']['tasks'];
    }
    elseif (array_key_exists('tasks', $draft)) {
      $task_rows = $draft['tasks'];
    }

    if ($task_rows !== NULL) {
      if (!is_array($task_rows) || $task_rows === [] || !array_is_list($task_rows)) {
        throw new \InvalidArgumentException('quest_task_draft_invalid');
      }
      $defaults = $this->arrayValue($this->arrayValue($draft, 'process_flow'), 'quest_defaults');
      if ($defaults === []) {
        $defaults = $this->arrayValue($draft, 'quest_defaults');
      }
      $default_prerequisites = $this->defaultPrerequisites($defaults, $draft);

      $tasks = [];
      foreach ($task_rows as $task_row) {
        if (!is_array($task_row)) {
          throw new \InvalidArgumentException('quest_task_draft_task_invalid');
        }
        $task_id = $this->nonEmptyString($task_row['task_id'] ?? NULL);
        if ($task_id === NULL) {
          throw new \InvalidArgumentException('quest_task_draft_task_id_required');
        }
        if (isset($tasks[$task_id])) {
          throw new \InvalidArgumentException('quest_task_draft_task_id_duplicate:' . $task_id);
        }
        $inline = [];
        if (array_key_exists('objectives', $task_row)) {
          $inline = $this->flattenObjectiveRows($task_row['objectives']);
        }
        $tasks[$task_id] = [
          'task_id' => $task_id,
          'prerequisites' => $this->taskPrerequisites($task_row, $default_prerequisites),
          'objectives' => $inline,
        ];
      }

      if (array_key_exists('objectives', $draft)) {
        $global_rows = $this->flattenObjectiveRows($draft['objectives']);
        foreach ($global_rows as $row) {
          $row_task_id = NULL;
          if (is_array($row)) {
            $row_task_id = $this->nonEmptyString($row['task_id'] ?? NULL);
          }
          if ($row_task_id === NULL) {
            if (count($tasks) !== 1) {
              throw new \InvalidArgumentException('quest_task_draft_objective_task_missing');
            }
            $row_task_id = (string) array_key_first($tasks);
          }
          if (!isset($tasks[$row_task_id])) {
            throw new \InvalidArgumentException('quest_task_draft_objective_task_unknown:' . $row_task_id);
          }
          $tasks[$row_task_id]['objectives'][] = $row;
        }
      }

      return [
        'tasks' => array_values($tasks),
        'draft_items' => $draft_items,
        'has_draft_items' => $has_draft_items,
      ];
    }

    if (array_key_exists('objectives', $draft)) {
      $rows = $this->flattenObjectiveRows($draft['objectives']);
    }
    elseif (array_key_exists('objectives_schema', $draft)) {
      $rows = $this->flattenObjectiveRows($draft['objectives_schema']);
    }
    elseif (isset($draft['objective_id'])) {
      $rows = [$draft];
    }
    else {
      throw new \InvalidArgumentException('quest_task_draft_invalid');
    }
    if ($rows === []) {
      throw new \InvalidArgumentException('quest_task_draft_invalid');
    }

    $container_task_id = $this->firstNonEmptyString([
      $draft['template_id'] ?? NULL,
      $draft['task_id'] ?? NULL,
      $draft['quest_id'] ?? NULL,
      $draft['id'] ?? NULL,
    ]);
    $prerequisites = $this->taskPrerequisites($draft, NULL);

    $row_task_ids = [];
    $has_task_ids = FALSE;
    foreach ($rows as $row) {
      $row_task_id = is_array($row) ? $this->nonEmptyString($row['task_id'] ?? NULL) : NULL;
      $row_task_ids[] = $row_task_id;
      if ($row_task_id !== NULL) {
        $has_task_ids = TRUE;
      }
    }

    $tasks = [];
    if ($has_task_ids) {
      foreach ($rows as $position => $row) {
        $task_id = $row_task_ids[$position] ?? $container_task_id;
        if ($task_id === NULL) {
          throw new \InvalidArgumentException('quest_task_draft_objective_task_missing');
        }
        if (!isset($tasks[$task_id])) {
          $tasks[$task_id] = [
            'task_id' => $task_id,
            'prerequisites' => NULL,
            'objectives' => [],
          ];
        }
        $tasks[$task_id]['objectives'][] = $row;
      }
      if (count($tasks) === 1) {
        $only = (string) array_key_first($tasks);
        $tasks[$only]['prerequisites'] = $prerequisites;
      }
    }
    else {
      $task_id = $container_task_id ?? 'quest';
      $tasks[$task_id] = [
        'task_id' => $task_id,
        'prerequisites' => $prerequisites,
        'objectives' => $rows,
      ];
    }

    return [
      'tasks' => array_values($tasks),
      'draft_items' => $draft_items,
      'has_draft_items' => $has_draft_items,
    ];
  }

  /**
   * Flattens objective row lists or phase containers into row candidates.
   *
   * @return array<int,mixed>
   *   Objective row candidates (kept unvalidated so row findings are reported).
   */
  private function flattenObjectiveRows(mixed $node): array {
    if (!is_array($node)) {
      throw new \InvalidArgumentException('quest_task_draft_objectives_invalid');
    }
    $rows = [];
    if (array_is_list($node)) {
      foreach ($node as $item) {
        if (!is_array($item)) {
          throw new \InvalidArgumentException('quest_task_draft_objective_invalid');
        }
        if (isset($item['objectives']) && is_array($item['objectives']) && !isset($item['type']) && !isset($item['objective_id'])) {
          $rows = array_merge($rows, $this->flattenObjectiveRows($item['objectives']));
        }
        else {
          $rows[] = $item;
        }
      }
      return $rows;
    }
    if (isset($node['objectives']) && is_array($node['objectives']) && !isset($node['type']) && !isset($node['objective_id'])) {
      return $this->flattenObjectiveRows($node['objectives']);
    }
    if (isset($node['type']) || isset($node['objective_id'])) {
      return [$node];
    }
    throw new \InvalidArgumentException('quest_task_draft_objectives_invalid');
  }

  /**
   * Validates a list of objective rows for one task.
   *
   * @param array<int,mixed> $rows
   *   Objective row candidates.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   * @param array<string,bool> $ancestors
   *   Ancestor objective IDs for cycle detection.
   */
  private function validateObjectiveList(array $rows, string $task_id, array $index, array &$context, array $ancestors, string $path): void {
    foreach ($rows as $position => $row) {
      $this->validateObjectiveRow($row, $task_id, $index, $context, $ancestors, $path . '[' . $position . ']');
    }
  }

  /**
   * Validates one objective row, including nested children.
   *
   * @param mixed $row
   *   Objective row candidate.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   * @param array<string,bool> $ancestors
   *   Ancestor objective IDs for cycle detection.
   */
  private function validateObjectiveRow(mixed $row, string $task_id, array $index, array &$context, array $ancestors, string $position_path): void {
    if (!is_array($row)) {
      $this->addIssue($context, 'objective_row_invalid', $position_path, 'Objective row must be an object.');
      return;
    }

    $context['objective_count']++;
    $objective_id = $this->nonEmptyString($row['objective_id'] ?? NULL);
    $objective_ref = $objective_id ?? $position_path;
    $path = 'tasks.' . $task_id . '.objectives.' . $objective_ref;

    if ($objective_id === NULL) {
      $this->addIssue($context, 'objective_id_required', $path, 'Objective row must set a non-empty objective_id.');
    }
    elseif (isset($context['seen_objective_ids'][$objective_id])) {
      $this->addIssue($context, 'objective_id_duplicate', $path, "Objective id '{$objective_id}' is duplicated within task '{$task_id}'.");
    }
    else {
      $context['seen_objective_ids'][$objective_id] = TRUE;
    }

    $type = $this->nonEmptyString($row['type'] ?? NULL);
    $type = $type !== NULL ? strtolower($type) : '';
    if (!in_array($type, self::OBJECTIVE_TYPES, TRUE)) {
      $this->addIssue($context, 'objective_type_invalid', $path, "Objective type '{$type}' is not one of: " . implode(', ', self::OBJECTIVE_TYPES) . '.');
      return;
    }

    $this->validateRequiredChecks($row, $type, $objective_id, $path, $context);
    $this->validateObjectiveTargets($row, $type, $task_id, $objective_id, $path, $index, $context);
    $this->validateObjectiveKindAndCounts($row, $type, $path, $context);
    $this->validateCompletionCriteria($row, $type, $objective_id, $path, $context);
    $this->validateObjectiveChildren($row, $type, $objective_id, $task_id, $path, $index, $context, $ancestors);
  }

  /**
   * Validates requires_check usage for an objective row.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function validateRequiredChecks(array $row, string $type, ?string $objective_id, string $path, array &$context): void {
    if (!array_key_exists('requires_check', $row) || $row['requires_check'] === NULL || $row['requires_check'] === '') {
      return;
    }
    $requires_check = is_string($row['requires_check']) ? trim($row['requires_check']) : '';
    if (!in_array($requires_check, self::REQUIRED_CHECKS, TRUE)) {
      $this->addIssue($context, 'requires_check_invalid', $path . '.requires_check', "requires_check must be one of: " . implode(', ', self::REQUIRED_CHECKS) . '.');
      return;
    }
    if ($type !== 'interact') {
      $this->addIssue($context, 'requires_check_not_allowed', $path . '.requires_check', "Only an interact objective may set requires_check.");
      return;
    }
    $target = $this->nonEmptyString($row['target'] ?? NULL);
    if ($target === NULL) {
      $this->addIssue($context, 'requires_check_target_required', $path . '.target', "An interact objective with requires_check must name a target.");
    }
  }

  /**
   * Validates and resolves all target fields for an objective row.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function validateObjectiveTargets(array $row, string $type, string $task_id, ?string $objective_id, string $path, array $index, array &$context): void {
    $allowed_fields = self::TARGET_FIELDS[$type];

    foreach (self::ALL_TARGET_FIELDS as $raw_field => $canonical) {
      if (!array_key_exists($raw_field, $row)) {
        continue;
      }
      $value = $row[$raw_field];
      if ($value === NULL || (is_string($value) && trim($value) === '') || $value === []) {
        continue;
      }
      if (!isset($allowed_fields[$canonical])) {
        $this->addIssue($context, 'objective_field_not_supported', $path . '.' . $raw_field, "Objective type '{$type}' does not use field '{$raw_field}'.");
      }
    }

    $found = [];
    foreach ($allowed_fields as $field => $candidate_types) {
      $found[$field] = $this->validateTargetField($field, $row, $candidate_types, $task_id, $objective_id, $path, $index, $context);
    }

    foreach (self::REQUIRED_TARGETS[$type] as $required_field) {
      if (($found[$required_field] ?? FALSE) === TRUE) {
        continue;
      }
      $candidate_types = self::TARGET_FIELDS[$type][$required_field];
      $this->addUnresolved($context, $task_id, $objective_id, $required_field, $candidate_types[0], NULL, 'binding_missing');
    }
  }

  /**
   * Validates and resolves one canonical target field.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<int,string> $candidate_types
   *   Binding types accepted for the field, in resolution order.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   *
   * @return bool
   *   TRUE when a non-empty identifier was supplied.
   */
  private function validateTargetField(string $field, array $row, array $candidate_types, string $task_id, ?string $objective_id, string $path, array $index, array &$context): bool {
    $aliases = self::FIELD_ALIASES[$field] ?? [$field];
    $value = NULL;
    $raw_field = $field;
    foreach ($aliases as $alias) {
      if (!array_key_exists($alias, $row) || $row[$alias] === NULL) {
        continue;
      }
      $candidate = $row[$alias];
      if (is_string($candidate)) {
        $candidate = trim($candidate);
        if ($candidate === '') {
          continue;
        }
      }
      elseif (is_int($candidate)) {
        $candidate = (string) $candidate;
      }
      else {
        $this->addIssue($context, 'objective_target_id_invalid', $path . '.' . $field, "Target field '{$alias}' must be a non-empty string identifier.");
        return TRUE;
      }
      $value = $candidate;
      $raw_field = $alias;
      break;
    }
    if ($value === NULL) {
      return FALSE;
    }

    $types = $candidate_types;
    $type_key = $field . '_type';
    if (array_key_exists($type_key, $row) && $row[$type_key] !== NULL && $row[$type_key] !== '') {
      $override = is_string($row[$type_key]) ? strtolower(trim($row[$type_key])) : '';
      if (!in_array($override, ReceiptObjectBindingIndex::TYPES, TRUE) || !in_array($override, $candidate_types, TRUE)) {
        $this->addIssue($context, 'objective_target_type_invalid', $path . '.' . $type_key, "Target type '{$override}' is not valid for '{$field}'.");
      }
      else {
        $types = [$override];
      }
    }

    $matches = $this->resolveBinding($index, $types, $value);
    if ($matches['status'] === 'resolved') {
      $context['resolved'][] = [
        'task_id' => $task_id,
        'objective_id' => $objective_id,
        'field' => $field,
        'type' => $matches['reference']['type'],
        'id' => $value,
        'kind' => $matches['reference']['kind'],
        'source' => $matches['reference']['source'],
      ];
      return TRUE;
    }

    $reason = $matches['status'] === 'ambiguous' ? 'binding_ambiguous' : 'binding_missing';
    $matched_type = $matches['type'] ?? $types[0];
    $this->addUnresolved($context, $task_id, $objective_id, $field, $matched_type, $value, $reason);
    return TRUE;
  }

  /**
   * Resolves an identifier against ordered binding types.
   *
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<int,string> $types
   *   Binding types to try in order.
   *
   * @return array{status:string,type?:string,reference?:array{type:string,id:string,kind:string,source:string}}
   *   Resolution outcome: resolved, ambiguous, or missing.
   */
  private function resolveBinding(array $index, array $types, string $id): array {
    foreach ($types as $type) {
      $entries = $index['bindings'][$type][$id] ?? NULL;
      if (!is_array($entries) || $entries === []) {
        continue;
      }
      if (count($entries) !== 1 || !is_array($entries[0] ?? NULL)) {
        return ['status' => 'ambiguous', 'type' => $type];
      }
      $entry = $entries[0];
      return [
        'status' => 'resolved',
        'type' => $type,
        'reference' => [
          'type' => is_string($entry['type'] ?? NULL) ? $entry['type'] : $type,
          'id' => is_string($entry['id'] ?? NULL) ? $entry['id'] : $id,
          'kind' => is_string($entry['kind'] ?? NULL) ? $entry['kind'] : '',
          'source' => is_string($entry['source'] ?? NULL) ? $entry['source'] : '',
        ],
      ];
    }
    return ['status' => 'missing'];
  }

  /**
   * Validates objective kind, required count, and required flag semantics.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function validateObjectiveKindAndCounts(array $row, string $type, string $path, array &$context): void {
    $expected_kind = self::TYPE_DEFAULT_COMPLETION_KIND[$type];

    if (array_key_exists('kind', $row) && $row['kind'] !== NULL && $row['kind'] !== '') {
      $kind = is_string($row['kind']) ? strtolower(trim($row['kind'])) : '';
      if (!in_array($kind, self::COMPLETION_KINDS, TRUE)) {
        $this->addIssue($context, 'objective_kind_invalid', $path . '.kind', "Objective kind '{$kind}' is not one of: " . implode(', ', self::COMPLETION_KINDS) . '.');
      }
      elseif ($kind !== $expected_kind) {
        $this->addIssue($context, 'objective_kind_mismatch', $path . '.kind', "Objective type '{$type}' completes by '{$expected_kind}', not '{$kind}'.");
      }
    }

    $required = $row['required'] ?? NULL;
    if ($expected_kind === 'count') {
      if (!is_numeric($required) || (int) $required < 1) {
        $this->addIssue($context, 'count_required_invalid', $path . '.required', "Objective type '{$type}' counts progress; set required to an integer of 1 or more.");
      }
      if (array_key_exists('target_count', $row) && $row['target_count'] !== NULL && $row['target_count'] !== '' && (!is_numeric($row['target_count']) || (int) $row['target_count'] < 1)) {
        $this->addIssue($context, 'objective_target_count_invalid', $path . '.target_count', 'target_count must be an integer of 1 or more.');
      }
    }
    elseif ($required !== NULL && $required !== '' && !in_array($required, [TRUE, 'true', '1', 1], TRUE)) {
      $this->addIssue($context, 'objective_required_not_allowed', $path . '.required', "Objective type '{$type}' completes when achieved; remove required.");
    }
  }

  /**
   * Validates optional completion_criteria for an objective row.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function validateCompletionCriteria(array $row, string $type, ?string $objective_id, string $path, array &$context): void {
    if (!array_key_exists('completion_criteria', $row) || $row['completion_criteria'] === NULL) {
      return;
    }
    $criteria = $row['completion_criteria'];
    if (!is_array($criteria)) {
      $this->addIssue($context, 'completion_criteria_invalid', $path . '.completion_criteria', 'completion_criteria must be an object.');
      return;
    }

    foreach (array_keys($criteria) as $key) {
      if (!in_array($key, self::COMPLETION_CRITERIA_KEYS, TRUE)) {
        $this->addIssue($context, 'completion_criteria_key_unknown', $path . '.completion_criteria.' . $key, "Unknown completion_criteria key '{$key}'.");
      }
    }

    $expected_kind = self::TYPE_DEFAULT_COMPLETION_KIND[$type];
    $kind = $expected_kind;
    if (array_key_exists('kind', $criteria)) {
      $raw_kind = is_string($criteria['kind']) ? strtolower(trim($criteria['kind'])) : '';
      if (!in_array($raw_kind, self::COMPLETION_KINDS, TRUE)) {
        $this->addIssue($context, 'completion_kind_invalid', $path . '.completion_criteria.kind', "Completion kind '{$raw_kind}' is not one of: " . implode(', ', self::COMPLETION_KINDS) . '.');
        $kind = NULL;
      }
      elseif ($raw_kind !== $expected_kind) {
        $this->addIssue($context, 'completion_kind_mismatch', $path . '.completion_criteria.kind', "Objective type '{$type}' completes by '{$expected_kind}', not '{$raw_kind}'.");
        $kind = $raw_kind;
      }
      else {
        $kind = $raw_kind;
      }
    }

    $metric = $criteria['metric'] ?? NULL;
    if (!is_string($metric) || trim($metric) === '') {
      $this->addIssue($context, 'completion_metric_required', $path . '.completion_criteria.metric', 'completion_criteria must set a non-empty metric.');
    }
    $description = $criteria['description'] ?? NULL;
    if (!is_string($description) || trim($description) === '') {
      $this->addIssue($context, 'completion_description_required', $path . '.completion_criteria.description', 'completion_criteria must set a non-empty description.');
    }

    if ($kind === 'count') {
      if (array_key_exists('target_count', $criteria) && (!is_int($criteria['target_count']) || $criteria['target_count'] < 1)) {
        $this->addIssue($context, 'completion_target_count_invalid', $path . '.completion_criteria.target_count', 'Count completion requires target_count to be an integer of 1 or more.');
      }
      if (array_key_exists('required_value', $criteria)) {
        $this->addIssue($context, 'completion_required_value_not_allowed', $path . '.completion_criteria.required_value', 'Count completion uses target_count, not required_value.');
      }
    }
    elseif ($kind !== NULL) {
      if (array_key_exists('required_value', $criteria) && !is_bool($criteria['required_value'])) {
        $this->addIssue($context, 'completion_required_value_invalid', $path . '.completion_criteria.required_value', 'required_value must be a boolean.');
      }
      if (array_key_exists('target_count', $criteria)) {
        $this->addIssue($context, 'completion_target_count_not_allowed', $path . '.completion_criteria.target_count', "Completion kind '{$kind}' uses required_value, not target_count.");
      }
    }

    if ($type === 'composite' && $kind !== NULL && $kind !== 'all_children') {
      $this->addIssue($context, 'composite_completion_kind_invalid', $path . '.completion_criteria.kind', 'Composite objectives complete only with all_children.');
    }
  }

  /**
   * Validates child objective structure and recursion.
   *
   * @param array<string,mixed> $row
   *   Objective row.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   * @param array<string,bool> $ancestors
   *   Ancestor objective IDs for cycle detection.
   */
  private function validateObjectiveChildren(array $row, string $type, ?string $objective_id, string $task_id, string $path, array $index, array &$context, array $ancestors): void {
    $children = $row['children'] ?? NULL;
    $children_present = $children !== NULL && $children !== '' && $children !== [];

    if ($type === 'composite' && (!is_array($children) || $children === [])) {
      $this->addIssue($context, 'composite_children_required', $path . '.children', 'Composite objectives require at least one child objective.');
      return;
    }
    if ($children_present && $type !== 'composite' && $type !== 'escort') {
      $this->addIssue($context, 'children_not_supported', $path . '.children', "Objective type '{$type}' does not support children.");
      return;
    }
    if (!$children_present) {
      return;
    }
    if (!is_array($children) || !array_is_list($children)) {
      $this->addIssue($context, 'children_invalid', $path . '.children', 'children must be a list of child objective objects.');
      return;
    }

    $child_ancestors = $ancestors;
    if ($objective_id !== NULL) {
      $child_ancestors[$objective_id] = TRUE;
    }
    foreach ($children as $position => $child) {
      $child_path = $path . '.children[' . $position . ']';
      if (!is_array($child)) {
        $this->addIssue($context, 'objective_child_invalid', $child_path, 'Child objective must be an object.');
        continue;
      }
      $child_id = $this->nonEmptyString($child['objective_id'] ?? NULL);
      if ($child_id !== NULL && isset($child_ancestors[$child_id])) {
        $this->addIssue($context, 'objective_children_cycle', $child_path, "Child objective '{$child_id}' creates a cycle.");
        continue;
      }
      $this->validateObjectiveRow($child, $task_id, $index, $context, $child_ancestors, $child_path);
    }
  }

  /**
   * Validates one task's quest prerequisites.
   *
   * completed_quests are campaign-level prerequisites; they may reference
   * quests outside this draft because ReceiptObjectBindingIndex does not bind
   * quest identifiers. Item prerequisites are resolved against the index.
   *
   * @param mixed $prerequisites
   *   Raw prerequisites value.
   * @param array<string,mixed> $index
   *   Binding index.
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function validatePrerequisites(mixed $prerequisites, string $task_id, array $index, array &$context): void {
    if ($prerequisites === NULL) {
      return;
    }
    $path = 'tasks.' . $task_id . '.prerequisites';
    if (!is_array($prerequisites)) {
      $this->addIssue($context, 'prerequisites_invalid', $path, 'prerequisites must be an object.');
      return;
    }

    foreach (array_keys($prerequisites) as $key) {
      if (!in_array($key, self::PREREQUISITE_KEYS, TRUE)) {
        $this->addIssue($context, 'prerequisite_key_unknown', $path . '.' . $key, "Unknown prerequisite key '{$key}'.");
      }
    }

    $levels = [];
    foreach (['level_min', 'level_max'] as $level_key) {
      if (!array_key_exists($level_key, $prerequisites)) {
        continue;
      }
      $level = $prerequisites[$level_key];
      if (!is_int($level) || $level < 1 || $level > 20) {
        $this->addIssue($context, 'prerequisite_level_invalid', $path . '.' . $level_key, 'Prerequisite level must be an integer from 1 to 20.');
      }
      else {
        $levels[$level_key] = $level;
      }
    }
    if (isset($levels['level_min'], $levels['level_max']) && $levels['level_min'] > $levels['level_max']) {
      $this->addIssue($context, 'prerequisite_level_range_invalid', $path . '.level_min', 'level_min must not exceed level_max.');
    }

    if (array_key_exists('completed_quests', $prerequisites)) {
      $completed = $prerequisites['completed_quests'];
      if (!is_array($completed) || !array_is_list($completed)) {
        $this->addIssue($context, 'prerequisite_completed_quests_invalid', $path . '.completed_quests', 'completed_quests must be a list of non-empty quest identifiers.');
      }
      else {
        foreach ($completed as $position => $quest_id) {
          if (!is_string($quest_id) || trim($quest_id) === '') {
            $this->addIssue($context, 'prerequisite_completed_quests_invalid', $path . '.completed_quests[' . $position . ']', 'completed_quests entries must be non-empty strings.');
            continue;
          }
          if (trim($quest_id) === $task_id) {
            $this->addIssue($context, 'prerequisite_completed_quest_self', $path . '.completed_quests[' . $position . ']', "Task '{$task_id}' cannot require itself as a completed quest.");
          }
        }
      }
    }

    if (array_key_exists('reputation', $prerequisites)) {
      $rows = $prerequisites['reputation'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->addIssue($context, 'prerequisite_reputation_invalid', $path . '.reputation', 'reputation must be a list of institution/minimum rows.');
      }
      else {
        foreach ($rows as $position => $row) {
          $row_path = $path . '.reputation[' . $position . ']';
          if (!is_array($row) || array_diff(array_keys($row), ['institution', 'minimum']) !== []
            || !array_key_exists('institution', $row) || !array_key_exists('minimum', $row)) {
            $this->addIssue($context, 'prerequisite_reputation_invalid', $row_path, 'Reputation prerequisite rows must contain exactly institution and minimum.');
            continue;
          }
          if (!is_string($row['institution']) || trim($row['institution']) === '' || !is_int($row['minimum'])) {
            $this->addIssue($context, 'prerequisite_reputation_invalid', $row_path, 'Reputation prerequisites require a non-empty institution and integer minimum.');
          }
        }
      }
    }

    if (array_key_exists('items', $prerequisites)) {
      $rows = $prerequisites['items'];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->addIssue($context, 'prerequisite_items_invalid', $path . '.items', 'items must be a list of item_id/quantity rows.');
      }
      else {
        foreach ($rows as $position => $row) {
          $row_path = $path . '.items[' . $position . ']';
          if (!is_array($row) || array_diff(array_keys($row), ['item_id', 'quantity']) !== []
            || !array_key_exists('item_id', $row) || !array_key_exists('quantity', $row)) {
            $this->addIssue($context, 'prerequisite_item_invalid', $row_path, 'Item prerequisite rows must contain exactly item_id and quantity.');
            continue;
          }
          if (!is_string($row['item_id']) || trim($row['item_id']) === '' || !is_int($row['quantity']) || $row['quantity'] < 1) {
            $this->addIssue($context, 'prerequisite_item_invalid', $row_path, 'Item prerequisites require a non-empty item_id and quantity of 1 or more.');
            continue;
          }
          $item_id = trim($row['item_id']);
          if ($context['has_draft_items'] && !isset($context['draft_items'][$item_id])) {
            $this->addIssue($context, 'prerequisite_item_unknown', $row_path . '.item_id', "Prerequisite item '{$item_id}' is not present in the draft item payload.");
          }
          $matches = $this->resolveBinding($index, [ReceiptObjectBindingIndex::TYPE_ITEM], $item_id);
          if ($matches['status'] === 'resolved') {
            $context['resolved'][] = [
              'task_id' => $task_id,
              'objective_id' => NULL,
              'field' => 'prerequisites.items',
              'type' => $matches['reference']['type'],
              'id' => $item_id,
              'kind' => $matches['reference']['kind'],
              'source' => $matches['reference']['source'],
            ];
          }
          else {
            $reason = $matches['status'] === 'ambiguous' ? 'binding_ambiguous' : 'binding_missing';
            $this->addUnresolved($context, $task_id, NULL, 'prerequisites.items', ReceiptObjectBindingIndex::TYPE_ITEM, $item_id, $reason);
          }
        }
      }
    }
  }

  /**
   * Adds one deterministic issue entry.
   *
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function addIssue(array &$context, string $code, string $path, string $message): void {
    $context['issues'][] = [
      'code' => $code,
      'path' => $path,
      'message' => $message,
    ];
  }

  /**
   * Adds one explicit unresolved binding reference.
   *
   * @param array<string,mixed> $context
   *   Shared validation context.
   */
  private function addUnresolved(array &$context, ?string $task_id, ?string $objective_id, string $field, string $type, ?string $id, string $reason): void {
    $context['unresolved'][] = [
      'task_id' => $task_id,
      'objective_id' => $objective_id,
      'field' => $field,
      'type' => $type,
      'id' => $id,
      'reason' => $reason,
    ];
  }

  /**
   * Returns prerequisites from a task row, falling back to quest defaults.
   *
   * @param array<string,mixed> $row
   *   Task or draft row.
   */
  private function taskPrerequisites(array $row, mixed $default): mixed {
    $metadata = $row['quest_metadata'] ?? NULL;
    if (is_array($metadata) && array_key_exists('prerequisites', $metadata)) {
      return $metadata['prerequisites'];
    }
    if (array_key_exists('prerequisites', $row)) {
      return $row['prerequisites'];
    }
    return $default;
  }

  /**
   * Returns prerequisites from quest defaults or the draft root.
   *
   * @param array<string,mixed> $defaults
   *   Quest defaults container.
   * @param array<string,mixed> $draft
   *   Draft root.
   */
  private function defaultPrerequisites(array $defaults, array $draft): mixed {
    $metadata = $defaults['quest_metadata'] ?? NULL;
    if (is_array($metadata) && array_key_exists('prerequisites', $metadata)) {
      return $metadata['prerequisites'];
    }
    if (array_key_exists('prerequisites', $defaults)) {
      return $defaults['prerequisites'];
    }
    if (array_key_exists('prerequisites', $draft)) {
      return $draft['prerequisites'];
    }
    return NULL;
  }

  /**
   * Extracts draft item identifiers from objects.items payloads.
   *
   * @param array<string,mixed> $draft
   *   Draft root.
   *
   * @return array<string,bool>
   *   Known draft item identifiers as keys.
   */
  private function draftItemIds(array $draft): array {
    $ids = [];
    $objects = $this->arrayValue($draft, 'objects');
    $containers = [];
    if (isset($objects['items']) && is_array($objects['items'])) {
      $items = $objects['items'];
      if (isset($items['generation_specs']) && is_array($items['generation_specs'])) {
        $containers[] = $items['generation_specs'];
      }
      $containers[] = $items;
    }
    foreach ($containers as $node) {
      $specs = [];
      if (isset($node['generation_specs']) && is_array($node['generation_specs'])) {
        $specs = $node['generation_specs'];
      }
      elseif (array_is_list($node)) {
        $specs = $node;
      }
      elseif (array_intersect(['item_id', 'id'], array_keys($node)) !== []) {
        $specs = [$node];
      }
      foreach ($specs as $spec) {
        if (!is_array($spec)) {
          continue;
        }
        foreach (['item_id', 'id'] as $key) {
          $id = $spec[$key] ?? NULL;
          if (is_string($id) && trim($id) !== '') {
            $ids[trim($id)] = TRUE;
          }
        }
      }
    }
    return $ids;
  }

  /**
   * Returns an array child value or an empty array.
   *
   * @param array<string,mixed> $node
   *   Parent container.
   *
   * @return array<string,mixed>
   *   Array value or empty array.
   */
  private function arrayValue(array $node, string $key): array {
    return isset($node[$key]) && is_array($node[$key]) ? $node[$key] : [];
  }

  /**
   * Returns a trimmed non-empty string or NULL.
   */
  private function nonEmptyString(mixed $value): ?string {
    if (!is_string($value)) {
      return NULL;
    }
    $value = trim($value);
    return $value === '' ? NULL : $value;
  }

  /**
   * Returns the first trimmed non-empty string value.
   *
   * @param array<int,mixed> $values
   *   Candidate values.
   */
  private function firstNonEmptyString(array $values): ?string {
    foreach ($values as $value) {
      $candidate = $this->nonEmptyString($value);
      if ($candidate !== NULL) {
        return $candidate;
      }
    }
    return NULL;
  }

}
