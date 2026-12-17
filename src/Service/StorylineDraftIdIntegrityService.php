<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Draft-scoped identifier integrity, reference rewriting, and tombstones.
 */
final class StorylineDraftIdIntegrityService {

  public const ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
  public const ID_MIN_LENGTH = 2;
  public const ID_MAX_LENGTH = 96;

  /**
   * Identity kind to row field map.
   */
  private const IDENTITY_FIELDS = [
    'task' => 'task_id',
    'objective' => 'objective_id',
    'approach' => 'approach_id',
    'decision' => 'decision_id',
    'choice' => 'choice_id',
    'goal' => 'goal_id',
    'scene' => 'scene_id',
    'chapter' => 'chapter_id',
    'item' => 'item_id',
  ];

  public function __construct(
    protected CanonicalCatalogService $catalog,
  ) {}

  /**
   * Active reserved identifier words from the canonical catalog.
   *
   * @return array<string, true>
   */
  public function reservedWords(): array {
    $reserved = [];
    foreach ($this->catalog->entries(CanonicalCatalogService::SET_RESERVED_IDS) as $entry) {
      $word = strtolower(trim((string) ($entry['payload']['word'] ?? '')));
      if ($word !== '') {
        $reserved[$word] = TRUE;
      }
    }
    return $reserved;
  }

  /**
   * Checks a single candidate identifier for one identity kind.
   *
   * @return array<int, array<string, mixed>>
   *   Findings ready for the draft validation stage.
   */
  public function identifierFindings(string $kind, string $id_value, array $payload): array {
    $findings = [];
    if (!isset(self::IDENTITY_FIELDS[$kind])) {
      throw new \InvalidArgumentException('storyline_draft_id_kind_invalid:' . $kind);
    }
    if ($id_value === '') {
      return $findings;
    }
    $length = strlen($id_value);
    if ($length < self::ID_MIN_LENGTH
      || $length > self::ID_MAX_LENGTH
      || preg_match(self::ID_PATTERN, $id_value) !== 1) {
      $findings[] = [
        'severity' => 'error',
        'code' => 'draft_id_malformed',
        'entity_type' => $kind,
        'entity_id' => $id_value,
        'message' => sprintf(
          'Identifier "%s" (%s) must be 2-96 lowercase letters, digits, and single hyphens.',
          $id_value,
          $kind,
        ),
      ];
    }
    $reserved = $this->reservedWords();
    if (isset($reserved[$id_value])) {
      $findings[] = [
        'severity' => 'error',
        'code' => 'draft_id_reserved_word',
        'entity_type' => $kind,
        'entity_id' => $id_value,
        'suggestion' => $kind . '-' . $id_value,
        'message' => sprintf(
          'Identifier "%s" (%s) is a reserved word; use "%s-%s".',
          $id_value,
          $kind,
          $kind,
          $id_value,
        ),
      ];
    }
    foreach ($this->tombstones($payload) as $tombstone) {
      if ($tombstone['kind'] === $kind && $tombstone['id'] === $id_value) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'draft_id_tombstoned',
          'entity_type' => $kind,
          'entity_id' => $id_value,
          'message' => sprintf(
            'Identifier "%s" (%s) was deleted from this draft and cannot be reused.',
            $id_value,
            $kind,
          ),
        ];
      }
    }
    return $findings;
  }

  /**
   * Runs all identifier integrity checks over one draft payload.
   *
   * @return array<int, array<string, mixed>>
   */
  public function findings(array $payload): array {
    $findings = [];
    $defined = [];
    foreach ($this->identityRows($payload) as $row) {
      $kind = $row['kind'];
      $id_value = $row['id'];
      $defined[$kind][$id_value] = ($defined[$kind][$id_value] ?? 0) + 1;
      $findings = array_merge(
        $findings,
        $this->identifierFindingsAtPath($kind, $id_value, $payload, $row['path']),
      );
    }
    foreach ($defined as $kind => $ids) {
      foreach ($ids as $id_value => $count) {
        if ($count > 1) {
          $findings[] = [
            'severity' => 'error',
            'code' => 'draft_id_duplicate',
            'entity_type' => $kind,
            'entity_id' => $id_value,
            'message' => sprintf(
              'Identifier "%s" (%s) is used %d times in this draft.',
              $id_value,
              $kind,
              $count,
            ),
          ];
        }
      }
    }
    foreach ($this->references($payload) as $reference) {
      $kind = $reference['kind'];
      $id_value = $reference['value'];
      if ($id_value === '' || $reference['identity'] ?? FALSE) {
        continue;
      }
      if (!isset($defined[$kind][$id_value])) {
        $findings[] = [
          'severity' => 'error',
          'code' => 'orphan_reference',
          'entity_type' => $kind,
          'entity_id' => $id_value,
          'path' => $reference['path'],
          'message' => sprintf(
            'Reference to %s "%s" at %s does not match any %s in this draft.',
            $kind,
            $id_value,
            $reference['path'],
            $kind,
          ),
        ];
      }
    }
    return $findings;
  }

  /**
   * Tombstones recorded in draft metadata.
   *
   * @return array<int, array{kind: string, id: string}>
   */
  public function tombstones(array $payload): array {
    $tombstones = [];
    foreach ((array) ($payload['metadata']['tombstones'] ?? []) as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $kind = trim((string) ($entry['kind'] ?? ''));
      $id_value = trim((string) ($entry['id'] ?? ''));
      if ($kind !== '' && $id_value !== '') {
        $tombstones[] = ['kind' => $kind, 'id' => $id_value];
      }
    }
    return $tombstones;
  }

  /**
   * Records one deleted identity so it cannot be reused.
   */
  public function addTombstone(array $payload, string $kind, string $id_value): array {
    foreach ($this->tombstones($payload) as $tombstone) {
      if ($tombstone['kind'] === $kind && $tombstone['id'] === $id_value) {
        return $payload;
      }
    }
    $payload['metadata']['tombstones'][] = ['kind' => $kind, 'id' => $id_value];
    return $payload;
  }

  /**
   * Lists referrers to one identity.
   *
   * @return array<int, string>
   */
  public function referrers(array $payload, string $kind, string $id_value): array {
    $paths = [];
    foreach ($this->references($payload) as $reference) {
      if ($reference['kind'] === $kind
        && $reference['value'] === $id_value
        && !($reference['identity'] ?? FALSE)) {
        $paths[] = $reference['path'];
      }
    }
    return $paths;
  }

  /**
   * Atomically rewrites the identity and every reference to it.
   *
   * @return array{payload: array, references_rewritten: int, referrers: int}
   */
  public function renameReferences(array $payload, string $kind, string $old_id, string $new_id): array {
    if (!isset(self::IDENTITY_FIELDS[$kind])) {
      throw new \InvalidArgumentException('storyline_draft_id_kind_invalid:' . $kind);
    }
    if ($old_id === '' || $old_id === $new_id) {
      throw new \InvalidArgumentException('storyline_draft_id_rename_noop');
    }
    $referrers = count($this->referrers($payload, $kind, $old_id));
    $rewritten = 0;
    $payload = $this->rewriteReferences($payload, $kind, $old_id, $new_id, $rewritten);
    return [
      'payload' => $payload,
      'references_rewritten' => $rewritten,
      'referrers' => $referrers,
    ];
  }

  /**
   * Defined identity rows in deterministic order.
   *
   * @return array<int, array{kind: string, id: string, path: string}>
   */
  private function identityRows(array $payload): array {
    $rows = [];
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $index => $task) {
      if (!is_array($task)) {
        continue;
      }
      $rows[] = [
        'kind' => 'task',
        'id' => (string) ($task['task_id'] ?? ''),
        'path' => '/process_flow/tasks/' . $index . '/task_id',
      ];
      $goal_id = trim((string) ($task['goal']['goal_id'] ?? ''));
      if ($goal_id !== '') {
        $rows[] = [
          'kind' => 'goal',
          'id' => $goal_id,
          'path' => '/process_flow/tasks/' . $index . '/goal/goal_id',
        ];
      }
      foreach ((array) ($task['approaches'] ?? []) as $approach_index => $approach) {
        if (!is_array($approach)) {
          continue;
        }
        $rows[] = [
          'kind' => 'approach',
          'id' => (string) ($approach['approach_id'] ?? ''),
          'path' => '/process_flow/tasks/' . $index . '/approaches/' . $approach_index . '/approach_id',
        ];
      }
    }
    foreach (['objectives', 'objective_completion_criteria'] as $collection) {
      foreach ((array) ($payload['process_flow'][$collection] ?? []) as $index => $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $rows[] = [
          'kind' => 'objective',
          'id' => (string) ($objective['objective_id'] ?? ''),
          'path' => '/process_flow/' . $collection . '/' . $index . '/objective_id',
        ];
      }
    }
    foreach ((array) ($payload['process_flow']['branch_choices'] ?? []) as $index => $choice) {
      if (!is_array($choice)) {
        continue;
      }
      $rows[] = [
        'kind' => 'decision',
        'id' => (string) ($choice['decision_id'] ?? ''),
        'path' => '/process_flow/branch_choices/' . $index . '/decision_id',
      ];
      $rows[] = [
        'kind' => 'choice',
        'id' => (string) ($choice['choice_id'] ?? ''),
        'path' => '/process_flow/branch_choices/' . $index . '/choice_id',
      ];
    }
    $scene_collection = array_key_exists('scenes', $payload['process_flow'] ?? [])
      && is_array($payload['process_flow']['scenes'] ?? NULL)
      ? 'scenes'
      : 'journal_entries';
    foreach ((array) ($payload['process_flow'][$scene_collection] ?? []) as $index => $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $rows[] = [
        'kind' => 'scene',
        'id' => (string) ($entry['scene_id'] ?? ''),
        'path' => '/process_flow/' . $scene_collection . '/' . $index . '/scene_id',
      ];
    }
    foreach ((array) ($payload['objects']['items']['generation_specs'] ?? []) as $index => $item) {
      if (!is_array($item)) {
        continue;
      }
      $rows[] = [
        'kind' => 'item',
        'id' => (string) ($item['item_id'] ?? ''),
        'path' => '/objects/items/generation_specs/' . $index . '/item_id',
      ];
    }
    return $this->withChapterRows($payload, $rows);
  }

  /**
   * Chapters have no collection; a chapter exists when referenced.
   *
   * @param array<int, array{kind: string, id: string, path: string}> $rows
   *   Previously collected identity rows.
   *
   * @return array<int, array{kind: string, id: string, path: string}>
   */
  private function withChapterRows(array $payload, array $rows): array {
    $seen = [];
    $walk = function (mixed $value, string $path) use (&$walk, &$seen, &$rows): void {
      if (!is_array($value)) {
        return;
      }
      foreach ($value as $key => $child) {
        $child_path = $path . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $key));
        if ($key === 'chapter_id' && is_string($child) && trim($child) !== '') {
          $chapter = trim($child);
          if (!isset($seen[$chapter])) {
            $seen[$chapter] = TRUE;
            $rows[] = [
              'kind' => 'chapter',
              'id' => $chapter,
              'path' => $child_path,
            ];
          }
        }
        else {
          $walk($child, $child_path);
        }
      }
    };
    $walk($payload['process_flow'] ?? [], '/process_flow');
    $walk($payload['objects'] ?? [], '/objects');
    return $rows;
  }

  /**
   * Findings for one defined identity at its declaration path.
   *
   * @return array<int, array<string, mixed>>
   */
  private function identifierFindingsAtPath(string $kind, string $id_value, array $payload, string $path): array {
    $findings = [];
    foreach ($this->identifierFindings($kind, $id_value, $payload) as $finding) {
      $finding['path'] = $path;
      $findings[] = $finding;
    }
    return $findings;
  }

  /**
   * Scans every reference field in a draft payload.
   *
   * @return array<int, array{kind: string, value: string, path: string, identity?: bool}>
   */
  private function references(array $payload): array {
    $references = [];
    $identity_paths = [];
    foreach ($this->identityRows($payload) as $row) {
      $identity_paths[$row['path']] = $row['kind'];
    }
    $walk = function (mixed $value, string $path, string $key = '', ?array $parent = NULL) use (&$walk, &$references, &$identity_paths): void {
      $kind = $this->referenceKind($key, $parent, $path);
      if (is_array($value)) {
        if ($kind !== NULL && array_is_list($value)) {
          foreach ($value as $index => $child) {
            $child_path = $path . '/' . $index;
            if (is_string($child) && trim($child) !== '') {
              $references[] = [
                'kind' => $kind,
                'value' => trim($child),
                'path' => $child_path,
                'identity' => FALSE,
              ];
            }
            elseif (is_array($child)) {
              $walk($child, $child_path, (string) $index, $value);
            }
          }
          return;
        }
        foreach ($value as $child_key => $child) {
          $child_path = $path . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $child_key));
          $walk($child, $child_path, (string) $child_key, $value);
        }
        return;
      }
      if ($kind === NULL || !is_string($value) || trim($value) === '') {
        return;
      }
      $references[] = [
        'kind' => $kind,
        'value' => trim($value),
        'path' => $path,
        'identity' => ($identity_paths[$path] ?? NULL) === $kind,
      ];
    };
    $walk($payload['process_flow'] ?? [], '/process_flow');
    $walk($payload['objects'] ?? [], '/objects');
    return $references;
  }

  /**
   * Maps one field key to its target identity kind.
   */
  private function referenceKind(string $key, ?array $parent, string $path = ''): ?string {
    $direct = [
      'task_id' => 'task',
      'unlocks_after' => 'task',
      'unlocks_to' => 'task',
      'target_task_id' => 'task',
      'source_task_id' => 'task',
      'quest_id' => 'task',
      'objective_id' => 'objective',
      'objective_ids' => 'objective',
      'approach_id' => 'approach',
      'decision_id' => 'decision',
      'choice_id' => 'choice',
      'decision_choice_id' => 'choice',
      'goal_id' => 'goal',
      'scene_id' => 'scene',
      'target_scene_id' => 'scene',
      'foreshadows_scene_id' => 'scene',
      'introduced_scene_id' => 'scene',
      'escalation_scene_ids' => 'scene',
      'resolved_scene_id' => 'scene',
      'resolved_scene_ids' => 'scene',
      'open_thread_scene_ids' => 'scene',
      'chapter_id' => 'chapter',
      'item_id' => 'item',
      'item' => 'item',
      'prerequisite_ids' => 'item',
    ];
    if (isset($direct[$key])) {
      return $direct[$key];
    }
    if ($key === 'items' && str_ends_with($path, '/rewards/items')) {
      return 'item';
    }
    if ($key === 'target_id') {
      $type = (string) ($parent['target_type'] ?? '');
      return in_array($type, ['task', 'scene', 'chapter'], TRUE) ? $type : NULL;
    }
    if ($key === 'subject_id') {
      return (string) ($parent['subject_type'] ?? '') === 'task' ? 'task' : NULL;
    }
    if ($key === 'source_id') {
      return (string) ($parent['type'] ?? '') === 'objective_result' ? 'objective' : NULL;
    }
    return NULL;
  }

  /**
   * Reports whether one identity is declared in the payload.
   */
  public function identityExists(array $payload, string $kind, string $id_value): bool {
    $kind = trim($kind);
    $id_value = trim($id_value);
    if (!isset(self::IDENTITY_FIELDS[$kind]) || $id_value === '') {
      return FALSE;
    }
    foreach ($this->identityRows($payload) as $row) {
      if ($row['kind'] === $kind && $row['id'] === $id_value) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Child identities removed together with their owning task.
   *
   * @return array<int, array{kind: string, id: string}>
   */
  public function nestedIdentities(array $payload, string $kind, string $id_value): array {
    if (trim($kind) !== 'task') {
      return [];
    }
    $id_value = trim($id_value);
    $nested = [];
    foreach ((array) ($payload['process_flow']['tasks'] ?? []) as $task) {
      if (!is_array($task) || (string) ($task['task_id'] ?? '') !== $id_value) {
        continue;
      }
      $goal_id = trim((string) ($task['goal']['goal_id'] ?? ''));
      if ($goal_id !== '') {
        $nested[] = ['kind' => 'goal', 'id' => $goal_id];
      }
      foreach ((array) ($task['approaches'] ?? []) as $approach) {
        $approach_id = is_array($approach)
          ? trim((string) ($approach['approach_id'] ?? ''))
          : '';
        if ($approach_id !== '') {
          $nested[] = ['kind' => 'approach', 'id' => $approach_id];
        }
      }
      break;
    }
    return $nested;
  }

  /**
   * Removes one identity declaration from its owning collection.
   */
  public function removeIdentity(array $payload, string $kind, string $id_value): array {
    $kind = trim($kind);
    $id_value = trim($id_value);
    if (!isset(self::IDENTITY_FIELDS[$kind]) || $id_value === '') {
      throw new \InvalidArgumentException('storyline_draft_id_kind_invalid:' . $kind);
    }
    if ($kind === 'chapter') {
      return $this->stripReferences($payload, $kind, $id_value);
    }
    if ($kind === 'item') {
      if (isset($payload['objects']['items']['generation_specs'])
        && is_array($payload['objects']['items']['generation_specs'])) {
        $payload['objects']['items']['generation_specs'] = array_values(array_filter(
          $payload['objects']['items']['generation_specs'],
          static fn(mixed $item): bool => !is_array($item)
            || (string) ($item['item_id'] ?? '') !== $id_value,
        ));
      }
      return $this->stripReferences($payload, $kind, $id_value);
    }
    $nested = $this->nestedIdentities($payload, $kind, $id_value);
    $process_flow = &$payload['process_flow'];
    if (!is_array($process_flow)) {
      return $payload;
    }
    if ($kind === 'task') {
      if (isset($process_flow['tasks']) && is_array($process_flow['tasks'])) {
        $process_flow['tasks'] = array_values(array_filter(
          $process_flow['tasks'],
          static fn(mixed $task): bool => !is_array($task)
            || (string) ($task['task_id'] ?? '') !== $id_value,
        ));
      }
    }
    elseif ($kind === 'objective') {
      foreach (['objectives', 'objective_completion_criteria'] as $list_key) {
        if (!isset($process_flow[$list_key]) || !is_array($process_flow[$list_key])) {
          continue;
        }
        $process_flow[$list_key] = array_values(array_filter(
          $process_flow[$list_key],
          static fn(mixed $objective): bool => !is_array($objective)
            || (string) ($objective['objective_id'] ?? '') !== $id_value,
        ));
      }
    }
    elseif ($kind === 'approach') {
      if (isset($process_flow['tasks']) && is_array($process_flow['tasks'])) {
        foreach ($process_flow['tasks'] as &$task) {
          if (!is_array($task) || !isset($task['approaches']) || !is_array($task['approaches'])) {
            continue;
          }
          $task['approaches'] = array_values(array_filter(
            $task['approaches'],
            static fn(mixed $approach): bool => !is_array($approach)
              || (string) ($approach['approach_id'] ?? '') !== $id_value,
          ));
        }
        unset($task);
      }
    }
    elseif ($kind === 'decision' || $kind === 'choice') {
      $field = self::IDENTITY_FIELDS[$kind];
      if (isset($process_flow['branch_choices']) && is_array($process_flow['branch_choices'])) {
        $process_flow['branch_choices'] = array_values(array_filter(
          $process_flow['branch_choices'],
          static fn(mixed $choice): bool => !is_array($choice)
            || (string) ($choice[$field] ?? '') !== $id_value,
        ));
      }
    }
    elseif ($kind === 'goal') {
      if (isset($process_flow['tasks']) && is_array($process_flow['tasks'])) {
        foreach ($process_flow['tasks'] as &$task) {
          if (is_array($task) && ($task['goal']['goal_id'] ?? NULL) === $id_value) {
            unset($task['goal']);
          }
        }
        unset($task);
      }
    }
    elseif ($kind === 'scene') {
      foreach (['scenes', 'journal_entries'] as $scene_collection) {
        if (isset($process_flow[$scene_collection]) && is_array($process_flow[$scene_collection])) {
          $process_flow[$scene_collection] = array_values(array_filter(
            $process_flow[$scene_collection],
            static fn(mixed $entry): bool => !is_array($entry)
              || (string) ($entry['scene_id'] ?? '') !== $id_value,
          ));
        }
      }
    }
    unset($process_flow);
    $payload = $this->stripReferences($payload, $kind, $id_value);
    foreach ($nested as $child) {
      $payload = $this->stripReferences(
        $payload,
        $child['kind'],
        $child['id'],
      );
    }
    return $payload;
  }

  /**
   * Removes every reference to one identity without deleting its row.
   */
  public function removeReferences(array $payload, string $kind, string $id_value): array {
    $kind = trim($kind);
    $id_value = trim($id_value);
    if (!isset(self::IDENTITY_FIELDS[$kind]) || $id_value === '') {
      throw new \InvalidArgumentException('storyline_draft_id_kind_invalid:' . $kind);
    }
    return $this->stripReferences($payload, $kind, $id_value, TRUE);
  }

  /**
   * Blanks or drops every reference to one identity.
   */
  private function stripReferences(array $payload, string $kind, string $id_value, bool $keep_identities = FALSE): array {
    $keep_paths = [];
    if ($keep_identities) {
      foreach ($this->references($payload) as $reference) {
        if ($reference['identity']) {
          $keep_paths[$reference['path']] = TRUE;
        }
      }
    }
    $walk = function (mixed &$value, string $path, string $key, ?array $parent) use (&$walk, $kind, $id_value, $keep_paths): void {
      if (isset($keep_paths[$path])) {
        return;
      }
      $target_kind = $this->referenceKind($key, $parent, $path);
      if ($target_kind === $kind && is_array($value) && array_is_list($value)) {
        $kept = [];
        foreach ($value as $index => &$child) {
          if (is_string($child) && $child === $id_value) {
            continue;
          }
          if (is_array($child)) {
            $walk($child, $path . '/' . $index, (string) $index, $value);
          }
          $kept[] = $child;
        }
        unset($child);
        $value = array_values($kept);
        return;
      }
      if ($target_kind === $kind && is_string($value) && $value === $id_value) {
        $value = '';
        return;
      }
      if (is_array($value)) {
        foreach ($value as $child_key => &$child) {
          $child_path = $path . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $child_key));
          $walk($child, $child_path, (string) $child_key, $value);
        }
        unset($child);
      }
    };
    foreach (['process_flow', 'objects'] as $section) {
      if (!isset($payload[$section]) || !is_array($payload[$section])) {
        continue;
      }
      foreach ($payload[$section] as $key => &$child) {
        $child_path = '/' . $section . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $key));
        $walk($child, $child_path, (string) $key, $payload[$section]);
      }
      unset($child);
    }
    return $payload;
  }

  /**
   * Rewrites every matching reference value in one pass.
   */
  private function rewriteReferences(array $payload, string $kind, string $old_id, string $new_id, int &$rewritten): array {
    $walk = function (mixed &$value, string $path, string $key, ?array $parent) use (&$walk, $kind, $old_id, $new_id, &$rewritten): void {
      $target_kind = $this->referenceKind($key, $parent, $path);
      if ($target_kind === $kind && is_array($value) && array_is_list($value)) {
        foreach ($value as $index => &$child) {
          if (is_string($child) && $child === $old_id) {
            $child = $new_id;
            $rewritten++;
          }
          elseif (is_array($child)) {
            $walk($child, $path . '/' . $index, (string) $index, $value);
          }
        }
        unset($child);
        return;
      }
      if ($target_kind === $kind && is_string($value)) {
        if ($value === $old_id) {
          $value = $new_id;
          $rewritten++;
        }
        return;
      }
      if (is_array($value)) {
        foreach ($value as $child_key => &$child) {
          $child_path = $path . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $child_key));
          $walk($child, $child_path, (string) $child_key, $value);
        }
        unset($child);
      }
    };
    $sections = ['process_flow', 'objects'];
    foreach ($sections as $section) {
      if (!isset($payload[$section]) || !is_array($payload[$section])) {
        continue;
      }
      foreach ($payload[$section] as $key => &$child) {
        $child_path = '/' . $section . '/' . str_replace('~', '~0', str_replace('/', '~1', (string) $key));
        $walk($child, $child_path, (string) $key, $payload[$section]);
      }
      unset($child);
    }
    return $payload;
  }

}
