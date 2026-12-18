<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Projects the typed dependency requirements of a storyline draft payload.
 *
 * One projection is the single source for required objects: objectives
 * (including the legacy objective_completion_criteria root), prerequisites,
 * rewards, scenes and branch effects. Every requirement is grouped by typed
 * identity and source so callers can tell apart a missing definition, an
 * authored draft spec, a canonical realization, and the runtime instance
 * count (for example one missing item definition x 7 required).
 */
final class QuestDependencyProjectionService {

  /**
   * Objective types whose `required` field is a count demand.
   */
  private const COUNTABLE_TYPES = [
    'collect',
    'gather',
    'acquire',
    'retrieve',
    'deliver',
    'item',
    'kill',
    'investigate',
  ];

  /**
   * Objective types whose target is a collectible item reference.
   */
  private const ITEM_TYPES = [
    'collect',
    'gather',
    'acquire',
    'retrieve',
    'deliver',
    'item',
  ];

  /**
   * Draft spec collection that carries each requirement type.
   */
  private const PRODUCERS = [
    'item' => 'items',
    'actor' => 'actors',
    'room' => 'rooms',
    'district' => 'districts',
    'quest' => 'tasks',
    'scene' => 'scenes',
    'institution' => 'institutions',
    'location' => 'location',
    'conflict' => 'storyline',
    'chapter' => 'storyline',
    'storyline' => 'storyline',
  ];

  public function __construct(
    private readonly ?CanonicalDefinitionService $definitions = NULL,
  ) {}

  /**
   * Parses one objective, reward or prerequisite count demand.
   *
   * Legacy integer strings are converted once; every other value is rejected
   * rather than coerced to zero or one.
   */
  public static function parseDemand(mixed $raw, string $context, bool $countable = TRUE): int {
    $parsed = self::tryParseDemand($raw, $context, $countable);
    if ($parsed['error'] !== NULL) {
      throw new \UnexpectedValueException($parsed['error']);
    }
    return $parsed['demand'];
  }

  /**
   * Converts a demand value without masking a malformed value.
   *
   * @return array{demand: int, error: ?string}
   *   The demand (or 1 when absent) and the rejection message when invalid.
   */
  private static function tryParseDemand(mixed $raw, string $context, bool $countable): array {
    if ($raw === NULL || $raw === '' || $raw === []) {
      return ['demand' => 1, 'error' => NULL];
    }
    if (is_bool($raw)) {
      return $raw ? ['demand' => 1, 'error' => NULL] : [
        'demand' => 0,
        'error' => 'quest_dependency_demand_invalid:' . $context . ':false',
      ];
    }
    if (is_int($raw)) {
      if ($raw < 1) {
        return ['demand' => 0, 'error' => 'quest_dependency_demand_invalid:' . $context . ':' . $raw];
      }
      if (!$countable && $raw > 1) {
        return ['demand' => 0, 'error' => 'quest_dependency_non_countable_quantity:' . $context . ':' . $raw];
      }
      return ['demand' => $raw, 'error' => NULL];
    }
    if (!is_string($raw)) {
      return ['demand' => 0, 'error' => 'quest_dependency_demand_invalid:' . $context . ':' . gettype($raw)];
    }
    $trimmed = trim($raw);
    if ($trimmed === '') {
      return ['demand' => 1, 'error' => NULL];
    }
    if (in_array(strtolower($trimmed), ['true', '1'], TRUE) && !$countable) {
      return ['demand' => 1, 'error' => NULL];
    }
    if (!ctype_digit($trimmed)) {
      return ['demand' => 0, 'error' => 'quest_dependency_demand_invalid:' . $context . ':' . $trimmed];
    }
    $value = (int) $trimmed;
    if ($value < 1) {
      return ['demand' => 0, 'error' => 'quest_dependency_demand_invalid:' . $context . ':' . $trimmed];
    }
    if (!$countable && $value > 1) {
      return ['demand' => 0, 'error' => 'quest_dependency_non_countable_quantity:' . $context . ':' . $trimmed];
    }
    return ['demand' => $value, 'error' => NULL];
  }

  /**
   * Projects all typed requirements of a draft payload.
   *
   * Malformed demand rows are reported in `findings`, retained as sources
   * with `demand_valid` false and excluded from runtime counts until the
   * authored value is repaired.
   */
  public function project(array $payload): array {
    $process_flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $specs = $this->draftSpecs($process_flow, $objects);
    $findings = [];
    $sources = [];

    $task_groups = [];
    foreach ((array) ($process_flow['branch_choices'] ?? []) as $choice_index => $choice) {
      if (!is_array($choice) || !empty($choice['terminal'])) {
        continue;
      }
      $source_task_id = trim((string) ($choice['source_task_id'] ?? ''));
      $target_task_id = trim((string) ($choice['target_task_id'] ?? ''));
      if ($target_task_id === '' && trim((string) ($choice['approach_id'] ?? '')) !== '') {
        $target_task_id = $this->approachTargetTaskId($process_flow, trim((string) $choice['approach_id']));
      }
      if ($target_task_id === '' || $target_task_id === $source_task_id) {
        continue;
      }
      $decision_id = trim((string) ($choice['decision_id'] ?? ''));
      $task_groups[$target_task_id] = 'branch:' . ($decision_id !== '' ? $decision_id : (string) $choice_index);
    }

    $task_ids = [];
    foreach ((array) ($process_flow['tasks'] ?? []) as $index => $task) {
      if (!is_array($task)) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      $task_ids[$task_id] = TRUE;
      $this->addSource($sources, $specs, [
        'type' => 'scene',
        'id' => trim((string) ($task['scene_id'] ?? '')),
        'source' => 'scene',
        'path' => 'process_flow.tasks[' . $index . '].scene_id',
        'task_id' => $task_id,
        'objective_id' => '',
        'owner_id' => $task_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'task:' . $task_id,
      ]);
      $this->collectTaskPrerequisites($task, $index, $task_id, $specs, $sources);
      foreach ((array) ($task['approaches'] ?? []) as $approach_index => $approach) {
        if (!is_array($approach)) {
          continue;
        }
        $this->collectApproach((string) $task_id, $index, $approach_index, $approach, $specs, $sources, $findings);
      }
    }

    $objectives = array_filter((array) ($process_flow['objectives'] ?? []), 'is_array');
    $objectives_key = 'objectives';
    if ($objectives === []) {
      $objectives = array_filter((array) ($process_flow['objective_completion_criteria'] ?? []), 'is_array');
      $objectives_key = 'objective_completion_criteria';
    }
    foreach ($objectives as $index => $objective) {
      $this->collectObjective(
        $objective,
        'process_flow.' . $objectives_key . '[' . $index . ']',
        $specs,
        $sources,
        $findings,
        $task_groups,
      );
    }

    foreach ((array) ($process_flow['branch_choices'] ?? []) as $index => $choice) {
      if (is_array($choice)) {
        $this->collectBranchChoice($choice, $index, $process_flow, $specs, $sources);
      }
    }

    foreach ((array) ($objects['items']['generation_specs'] ?? []) as $index => $item) {
      if (is_array($item)) {
        $this->collectItemSpecDependencies($item, $index, $task_ids, $specs, $sources);
      }
    }

    foreach ((array) ($objects['actors']['generation_specs'] ?? []) as $index => $actor) {
      if (is_array($actor)) {
        $this->collectActorSpecDependencies($actor, $index, $specs, $sources);
      }
    }

    $requirements = $this->groupRequirements($sources, $specs);
    $this->collectSupplyFindings($requirements, $findings);
    $item_dependencies = $this->buildItemDependencies($requirements);
    return [
      'requirements' => $requirements,
      'item_dependencies' => $item_dependencies,
      'findings' => $findings,
    ];
  }

  /**
   * Legacy hierarchy map of item dependencies keyed by item ID.
   */
  public function itemDependencies(array $payload): array {
    return $this->project($payload)['item_dependencies'];
  }

  /**
   * Base reward record derived from item specs linked to one task.
   *
   * Approach rewards stay on approach blocks and are never folded into the
   * base quest reward contract.
   */
  public function questRewards(array $payload, string $task_id): array {
    $requirements = $this->project($payload)['requirements'];
    $reward_items = [];
    foreach ($requirements as $requirement) {
      if ($requirement['type'] !== 'item') {
        continue;
      }
      foreach ($requirement['sources'] as $source) {
        if (($source['source'] ?? '') !== 'reward' || ($source['task_id'] ?? '') !== $task_id) {
          continue;
        }
        $path = (string) ($source['path'] ?? '');
        if (str_contains($path, '.approaches[') && str_contains($path, '.rewards.items[')) {
          continue;
        }
        $reward_items[$requirement['id']] = [
          'item_id' => $requirement['id'],
          'quantity' => 1,
        ];
      }
    }
    return [
      'xp' => 60,
      'gold' => 0,
      'items' => array_values($reward_items),
    ];
  }

  public function questPrerequisites(array $payload, string $task_id, string $storyline_id = ''): array {
    $requirements = $this->project($payload)['requirements'];
    $predecessors = [];
    foreach ($requirements as $requirement) {
      if ($requirement['type'] !== 'quest' || $requirement['id'] === $task_id) {
        continue;
      }
      foreach ($requirement['sources'] as $source) {
        if ($source['source'] === 'prerequisite' && $source['task_id'] === $task_id) {
          $predecessors[$requirement['id']] = TRUE;
        }
      }
    }
    if ($predecessors === []) {
      return [];
    }
    $completed = [];
    foreach (array_keys($predecessors) as $predecessor) {
      $completed[] = $storyline_id !== ''
        ? StorylineQuestRecordBuilder::scopedQuestId($storyline_id, $predecessor)
        : $predecessor;
    }
    return ['completed_quests' => array_values(array_unique($completed))];
  }

  private function approachTargetTaskId(array $process_flow, string $approach_id): string {
    foreach ((array) ($process_flow['tasks'] ?? []) as $task) {
      foreach ((array) ($task['approaches'] ?? []) as $approach) {
        if (is_array($approach) && trim((string) ($approach['approach_id'] ?? '')) === $approach_id) {
          return trim((string) ($approach['target_task_id'] ?? ''));
        }
      }
    }
    return '';
  }

  /**
   * Draft spec presence maps keyed by requirement type and ID.
   *
   * @return array<string, array<string, array{id: string, path: string, spec: array}>>
   *   Draft specs indexed by type then identity.
   */
  private function draftSpecs(array $process_flow, array $objects): array {
    $specs = [
      'item' => [],
      'actor' => [],
      'room' => [],
      'district' => [],
      'scene' => [],
      'quest' => [],
      'institution' => [],
    ];
    $groups = [
      'item' => [$objects['items']['generation_specs'] ?? [], 'objects.items.generation_specs', 'item_id'],
      'actor' => [$objects['actors']['generation_specs'] ?? [], 'objects.actors.generation_specs', 'actor_id'],
      'room' => [$objects['rooms']['generation_specs'] ?? [], 'objects.rooms.generation_specs', 'room_id'],
      'district' => [$objects['dungeons']['generation_specs'] ?? [], 'objects.dungeons.generation_specs', 'dungeon_id'],
      'institution' => [$objects['institutions'] ?? [], 'objects.institutions', 'institution_id'],
    ];
    foreach ($groups as $type => [$entries, $base_path, $id_key]) {
      foreach ((array) $entries as $index => $spec) {
        if (!is_array($spec)) {
          continue;
        }
        $id = trim((string) ($spec[$id_key] ?? ''));
        if ($id !== '') {
          $specs[$type][$id] = [
            'id' => $id,
            'path' => $base_path . '[' . $index . ']',
            'spec' => $spec,
          ];
        }
      }
    }
    $scene_collection = array_key_exists('scenes', $process_flow) && is_array($process_flow['scenes'])
      ? 'scenes'
      : 'journal_entries';
    foreach ((array) ($process_flow[$scene_collection] ?? []) as $index => $scene) {
      if (!is_array($scene)) {
        continue;
      }
      $id = trim((string) ($scene['scene_id'] ?? ''));
      if ($id !== '') {
        $specs['scene'][$id] = [
          'id' => $id,
          'path' => 'process_flow.' . $scene_collection . '[' . $index . ']',
          'spec' => $scene,
        ];
      }
    }
    foreach ((array) ($process_flow['tasks'] ?? []) as $index => $task) {
      if (!is_array($task)) {
        continue;
      }
      $id = trim((string) ($task['task_id'] ?? ''));
      if ($id !== '') {
        $specs['quest'][$id] = [
          'id' => $id,
          'path' => 'process_flow.tasks[' . $index . ']',
          'spec' => $task,
        ];
      }
    }
    return $specs;
  }

  private function collectTaskPrerequisites(
    array $task,
    int $index,
    string $task_id,
    array $specs,
    array &$sources,
  ): void {
    foreach ($this->referenceList($task['unlocks_after'] ?? []) as $reference) {
      if ($reference === $task_id) {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => 'quest',
        'id' => $reference,
        'source' => 'prerequisite',
        'path' => 'process_flow.tasks[' . $index . '].unlocks_after',
        'task_id' => $task_id,
        'objective_id' => '',
        'owner_id' => $task_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'prerequisite:' . $task_id,
      ]);
    }
    foreach ($this->referenceList($task['unlocks_to'] ?? []) as $target_task_id) {
      if ($target_task_id === $task_id) {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => 'quest',
        'id' => $task_id,
        'source' => 'prerequisite',
        'path' => 'process_flow.tasks[' . $index . '].unlocks_to',
        'task_id' => $target_task_id,
        'objective_id' => '',
        'owner_id' => $task_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'prerequisite:' . $target_task_id,
      ]);
    }
    foreach ((array) ($task['approaches'] ?? []) as $approach_index => $approach) {
      if (!is_array($approach) || !empty($approach['terminal'])) {
        continue;
      }
      $target_task_id = trim((string) ($approach['target_task_id'] ?? ''));
      if ($target_task_id === '' || $target_task_id === $task_id) {
        continue;
      }
      $approach_id = trim((string) ($approach['approach_id'] ?? ''));
      $this->addSource($sources, $specs, [
        'type' => 'quest',
        'id' => $task_id,
        'source' => 'prerequisite',
        'path' => 'process_flow.tasks[' . $index . '].approaches[' . $approach_index . '].target_task_id',
        'task_id' => $target_task_id,
        'objective_id' => '',
        'owner_id' => $approach_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'prerequisite:' . $target_task_id,
      ]);
    }
  }

  private function collectApproach(
    string $task_id,
    int $task_index,
    int $approach_index,
    array $approach,
    array $specs,
    array &$sources,
    array &$findings,
  ): void {
    $approach_id = trim((string) ($approach['approach_id'] ?? ''));
    $group = 'approach:' . $task_id . ':' . $approach_id;
    foreach ((array) ($approach['rewards']['items'] ?? []) as $item_index => $reward) {
      $item_id = '';
      $quantity = 1;
      if (is_string($reward)) {
        $item_id = trim($reward);
      }
      elseif (is_array($reward)) {
        $item_id = trim((string) ($reward['item_id'] ?? $reward['id'] ?? ''));
        $quantity = $reward['quantity'] ?? 1;
      }
      if ($item_id === '') {
        continue;
      }
      $context = 'process_flow.tasks[' . $task_index . '].approaches[' . $approach_index . '].rewards.items[' . $item_index . ']';
      $parsed = self::tryParseDemand($quantity, $context, TRUE);
      if ($parsed['error'] !== NULL) {
        $findings[] = [
          'code' => 'quest_dependency_reward_quantity_invalid',
          'message' => $parsed['error'],
          'path' => $context,
        ];
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => 'item',
        'id' => $item_id,
        'source' => 'reward',
        'path' => $context,
        'task_id' => $task_id,
        'objective_id' => '',
        'owner_id' => $approach_id,
        'purpose' => '',
        'required' => (string) $quantity,
        'demand' => $parsed['demand'],
        'exclusive_group' => $group,
      ]);
    }
  }

  private function collectObjective(
    array $objective,
    string $path,
    array $specs,
    array &$sources,
    array &$findings,
    array $task_groups = [],
  ): void {
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $task_id = trim((string) ($objective['task_id'] ?? $objective['quest_id'] ?? ''));
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $raw_value = $objective['required'] ?? $objective['quantity'] ?? '';
    $raw_required = match (TRUE) {
      is_string($raw_value) => trim($raw_value),
      is_int($raw_value) => (string) $raw_value,
      is_bool($raw_value) => $raw_value ? 'true' : 'false',
      is_scalar($raw_value) => (string) $raw_value,
      default => gettype($raw_value),
    };
    $countable = in_array($type, self::COUNTABLE_TYPES, TRUE);
    $parsed = self::tryParseDemand($raw_value, $path, $countable);
    if ($parsed['error'] !== NULL) {
      $findings[] = [
        'code' => 'quest_dependency_demand_invalid',
        'message' => $parsed['error'],
        'path' => $path,
        'task_id' => $task_id,
        'objective_id' => $objective_id,
      ];
    }
    $demand = $parsed['demand'];

    $identity = 'interchangeable';
    $raw_identity = strtolower(trim((string) ($objective['identity'] ?? $objective['collect_identity'] ?? '')));
    if (!empty($objective['distinct']) || in_array($raw_identity, ['distinct', 'unique', 'individual'], TRUE)) {
      $identity = 'distinct';
    }
    $runtime_spawn = TRUE;
    $supply_source = strtolower(trim((string) ($objective['supply_source'] ?? $objective['spawn_source'] ?? '')));
    if (array_key_exists('runtime_spawn', $objective)) {
      $runtime_spawn = (bool) $objective['runtime_spawn'];
    }
    if (array_key_exists('spawn', $objective)) {
      $spawn = $objective['spawn'];
      if (is_bool($spawn)) {
        $runtime_spawn = $spawn;
      }
      elseif (is_string($spawn)) {
        $runtime_spawn = !in_array(strtolower(trim($spawn)), ['none', 'false', '0', 'authored', 'placed', 'world'], TRUE);
      }
    }
    if ($supply_source === '') {
      $supply_source = $runtime_spawn ? 'runtime' : 'authored';
    }
    elseif (in_array($supply_source, ['authored', 'placed', 'world', 'none'], TRUE)) {
      $runtime_spawn = FALSE;
    }
    elseif ($supply_source === 'runtime') {
      $runtime_spawn = TRUE;
    }
    $shared = !empty($objective['shares_supply']) || !empty($objective['shared_supply'])
      || (array_key_exists('consumes', $objective) && !(bool) $objective['consumes']);
    $base_group = trim((string) ($objective['exclusive_group'] ?? $objective['mutual_exclusion_group'] ?? ''));
    if ($base_group === '' && $objective_id !== '' && isset($task_groups[$task_id])) {
      $base_group = $task_groups[$task_id];
    }

    $item_ref = trim((string) ($objective['item'] ?? $objective['item_id'] ?? $objective['target_item_id'] ?? $objective['required_item_id'] ?? ''));
    if ($item_ref === '' && in_array($type, self::ITEM_TYPES, TRUE)) {
      $item_ref = trim((string) ($objective['target'] ?? ''));
    }
    $valid = $parsed['error'] === NULL;
    $required_candidate = $countable && ctype_digit($raw_required) && (int) $raw_required > 0
      ? (int) $raw_required
      : 0;

    $declared_items = [];
    if (is_array($objective['items'] ?? NULL)) {
      foreach ($objective['items'] as $item_index => $entry) {
        $entry_id = '';
        $entry_raw = 1;
        if (is_string($entry)) {
          $entry_id = trim($entry);
        }
        elseif (is_array($entry)) {
          $entry_id = trim((string) ($entry['item'] ?? $entry['item_id'] ?? $entry['id'] ?? $entry['target_item_id'] ?? $entry['required_item_id'] ?? ''));
          $entry_raw = $entry['required'] ?? $entry['quantity'] ?? 1;
        }
        if ($entry_id !== '') {
          $declared_items[] = ['id' => $entry_id, 'raw' => $entry_raw, 'index' => $item_index];
        }
      }
    }

    $group_for = static function (string $item_id) use ($identity, $shared, $base_group, $objective_id, $task_id, $path): string {
      if ($shared) {
        return 'share:item:' . ($item_id !== '' ? $item_id : $objective_id . ':' . $path);
      }
      if ($base_group !== '') {
        return $base_group;
      }
      return $objective_id !== '' ? 'objective:' . $task_id . ':' . $objective_id : $path;
    };

    $add_item_source = function (string $item_id, string $source_identity, mixed $source_raw, string $source_required, int $source_demand, bool $source_valid, int $source_count, string $source_path) use (&$sources, $specs, $objective_id, $task_id, $runtime_spawn, $supply_source, $shared, $group_for): void {
      $this->addSource($sources, $specs, [
        'type' => 'item',
        'id' => $item_id,
        'source' => 'objective',
        'path' => $source_path,
        'task_id' => $task_id,
        'objective_id' => $objective_id,
        'owner_id' => $objective_id,
        'purpose' => '',
        'required' => $source_required,
        'demand' => $source_valid ? $source_demand : 0,
        'demand_valid' => $source_valid,
        'required_count_candidate' => $source_valid ? $source_count : 0,
        'exclusive_group' => $group_for($item_id),
        'identity' => $source_identity,
        'runtime_spawn' => $runtime_spawn,
        'supply_source' => $supply_source,
        'shared' => $shared,
      ]);
    };

    if ($declared_items !== []) {
      $objective_demand = $valid ? $demand : 0;
      if ($identity === 'distinct' && $valid && $objective_demand > 0 && count($declared_items) !== $objective_demand) {
        $findings[] = [
          'code' => 'quest_dependency_distinct_identity_missing',
          'message' => 'quest_dependency_distinct_identity_missing:' . $path . ':' . $objective_demand . ':' . count($declared_items),
          'path' => $path,
          'task_id' => $task_id,
          'objective_id' => $objective_id,
          'demand' => $objective_demand,
          'identities' => count($declared_items),
        ];
        $objective_demand = 0;
        $valid = FALSE;
      }
      foreach ($declared_items as $entry) {
        $entry_path = $path . '.items[' . $entry['index'] . ']';
        $entry_parse = self::tryParseDemand($entry['raw'], $entry_path, $countable);
        if ($entry_parse['error'] !== NULL) {
          $findings[] = [
            'code' => 'quest_dependency_demand_invalid',
            'message' => $entry_parse['error'],
            'path' => $entry_path,
            'task_id' => $task_id,
            'objective_id' => $objective_id,
          ];
        }
        $entry_valid = $entry_parse['error'] === NULL && $objective_demand > 0;
        $entry_required = is_string($entry['raw']) ? trim($entry['raw']) : (string) $entry['raw'];
        $add_item_source(
          $entry['id'],
          $identity,
          $entry['raw'],
          $entry_required,
          $entry_valid ? $entry_parse['demand'] : 0,
          $entry_valid,
          $entry_valid ? $entry_parse['demand'] : 0,
          $entry_path,
        );
      }
    }
    elseif ($item_ref !== '') {
      if ($identity === 'distinct' && $valid && $demand > 1) {
        $findings[] = [
          'code' => 'quest_dependency_distinct_identity_missing',
          'message' => 'quest_dependency_distinct_identity_missing:' . $path . ':' . $demand . ':1',
          'path' => $path,
          'task_id' => $task_id,
          'objective_id' => $objective_id,
          'demand' => $demand,
          'identities' => 1,
        ];
        $valid = FALSE;
      }
      $source_count = $identity === 'distinct'
        ? ($valid ? 1 : 0)
        : (!$valid ? 0 : $required_candidate);
      $add_item_source(
        $item_ref,
        $identity,
        $raw_required,
        $raw_required,
        $valid ? $demand : 0,
        $valid,
        $source_count,
        $path,
      );
    }

    $target = trim((string) ($objective['target'] ?? ''));
    if ($target !== '' && $item_ref === '') {
      $actor_valid = $valid;
      $actor_demand = $valid ? $demand : 0;
      if ($actor_valid && $actor_demand > 1 && !$this->declaresActorCount($specs['actor'][$target]['spec'] ?? NULL)) {
        $findings[] = [
          'code' => 'quest_dependency_actor_count_metric_missing',
          'message' => 'quest_dependency_actor_count_metric_missing:' . $path . ':' . $target,
          'path' => $path,
          'task_id' => $task_id,
          'objective_id' => $objective_id,
        ];
        $actor_valid = FALSE;
        $actor_demand = 0;
      }
      $this->addSource($sources, $specs, [
        'type' => 'actor',
        'id' => $target,
        'source' => 'objective',
        'path' => $path,
        'task_id' => $task_id,
        'objective_id' => $objective_id,
        'owner_id' => $objective_id,
        'purpose' => '',
        'required' => $raw_required,
        'demand' => $actor_demand,
        'demand_valid' => $actor_valid,
        'exclusive_group' => $base_group !== '' ? $base_group : ($objective_id !== '' ? 'objective:' . $task_id . ':' . $objective_id : $path),
      ]);
    }

    $location_refs = [
      'location' => trim((string) ($objective['location'] ?? '')),
      'location_id' => trim((string) ($objective['location_id'] ?? '')),
      'destination' => trim((string) ($objective['destination'] ?? '')),
      'destination_id' => trim((string) ($objective['destination_id'] ?? '')),
    ];
    foreach (array_unique(array_filter($location_refs)) as $location_id) {
      $location_type = isset($specs['room'][$location_id])
        ? 'room'
        : (isset($specs['district'][$location_id]) ? 'district' : 'location');
      $this->addSource($sources, $specs, [
        'type' => $location_type,
        'id' => $location_id,
        'source' => 'objective',
        'path' => $path,
        'task_id' => $task_id,
        'objective_id' => $objective_id,
        'owner_id' => $objective_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $base_group !== '' ? $base_group : ($objective_id !== '' ? 'objective:' . $task_id . ':' . $objective_id : $path),
      ]);
    }

    foreach (['objectives', 'children', 'sub_objectives'] as $nested_key) {
      $nested = $objective[$nested_key] ?? NULL;
      if (!is_array($nested)) {
        continue;
      }
      foreach ($nested as $nested_index => $child) {
        if (!is_array($child)) {
          continue;
        }
        if (trim((string) ($child['task_id'] ?? $child['quest_id'] ?? '')) === '' && $task_id !== '') {
          $child['task_id'] = $task_id;
        }
        $child_path = $path . '.' . $nested_key . '[' . $nested_index . ']';
        $this->collectObjective($child, $child_path, $specs, $sources, $findings, $task_groups);
      }
    }
  }

  private function collectBranchChoice(
    array $choice,
    int $index,
    array $process_flow,
    array $specs,
    array &$sources,
  ): void {
    $source_task_id = trim((string) ($choice['source_task_id'] ?? ''));
    $decision_id = trim((string) ($choice['decision_id'] ?? ''));
    $choice_id = trim((string) ($choice['choice_id'] ?? ''));
    $exclusive_group = 'choice:' . ($decision_id !== '' ? $decision_id : $index) . ':' . $choice_id;
    if (empty($choice['terminal'])) {
      $target = trim((string) ($choice['target_task_id'] ?? ''));
      if ($target === '' && trim((string) ($choice['approach_id'] ?? '')) !== '') {
        $target = $this->approachTargetTaskId($process_flow, trim((string) $choice['approach_id']));
      }
      if ($source_task_id !== '' && $target !== '' && $target !== $source_task_id) {
        $this->addSource($sources, $specs, [
          'type' => 'quest',
          'id' => $source_task_id,
          'source' => 'prerequisite',
          'path' => 'process_flow.branch_choices[' . $index . '].target_task_id',
          'task_id' => $target,
          'objective_id' => '',
          'owner_id' => $choice_id,
          'purpose' => '',
          'required' => '',
          'demand' => 1,
          'exclusive_group' => 'prerequisite:' . $target,
        ]);
      }
    }
    $effects = is_array($choice['effects'] ?? NULL) ? $choice['effects'] : [];
    foreach ((array) ($effects['environment'] ?? []) as $effect_index => $effect) {
      if (!is_array($effect)) {
        continue;
      }
      $target_type = strtolower(trim((string) ($effect['target_type'] ?? '')));
      $target_id = trim((string) ($effect['target_id'] ?? ''));
      if ($target_id === '' || !in_array($target_type, ['room', 'district', 'location'], TRUE)) {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => $target_type,
        'id' => $target_id,
        'source' => 'effect',
        'path' => 'process_flow.branch_choices[' . $index . '].effects.environment[' . $effect_index . ']',
        'task_id' => $source_task_id,
        'objective_id' => '',
        'owner_id' => $choice_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'existence:' . $target_type . ':' . $target_id,
        'runtime' => FALSE,
      ]);
    }
    foreach ((array) ($effects['storyline'] ?? []) as $effect_index => $effect) {
      if (!is_array($effect)) {
        continue;
      }
      $target_type = strtolower(trim((string) ($effect['target_type'] ?? '')));
      $target_id = trim((string) ($effect['target_id'] ?? ''));
      $mapped = [
        'task' => 'quest',
        'scene' => 'scene',
        'conflict' => 'conflict',
        'chapter' => 'chapter',
        'storyline' => 'storyline',
      ][$target_type] ?? '';
      if ($target_id === '' || $mapped === '') {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => $mapped,
        'id' => $target_id,
        'source' => 'effect',
        'path' => 'process_flow.branch_choices[' . $index . '].effects.storyline[' . $effect_index . ']',
        'task_id' => $source_task_id,
        'objective_id' => '',
        'owner_id' => $choice_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'existence:' . $mapped . ':' . $target_id,
        'runtime' => FALSE,
      ]);
    }
    foreach ((array) ($effects['actors'] ?? []) as $effect_index => $effect) {
      if (!is_array($effect)) {
        continue;
      }
      $actor_id = trim((string) ($effect['actor_id'] ?? ''));
      if ($actor_id === '') {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => 'actor',
        'id' => $actor_id,
        'source' => 'effect',
        'path' => 'process_flow.branch_choices[' . $index . '].effects.actors[' . $effect_index . ']',
        'task_id' => $source_task_id,
        'objective_id' => '',
        'owner_id' => $choice_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => 'existence:actor:' . $actor_id,
        'runtime' => FALSE,
      ]);
    }
  }

  private function collectItemSpecDependencies(
    array $item,
    int $index,
    array $task_ids,
    array $specs,
    array &$sources,
  ): void {
    $item_id = trim((string) ($item['item_id'] ?? ''));
    if ($item_id === '') {
      return;
    }
    $quest_id = trim((string) ($item['quest_id'] ?? ''));
    $path = 'objects.items.generation_specs[' . $index . ']';
    $is_reward = strtolower(trim((string) ($item['acquisition'] ?? ''))) === 'reward'
      || trim((string) ($item['reward'] ?? '')) !== '';
    if ($is_reward) {
      $this->addSource($sources, $specs, [
        'type' => 'item',
        'id' => $item_id,
        'source' => 'reward',
        'path' => $path,
        'task_id' => $quest_id,
        'objective_id' => '',
        'owner_id' => $item_id,
        'purpose' => trim((string) ($item['purpose'] ?? '')),
        'required' => '1',
        'demand' => 1,
        'exclusive_group' => $path,
        'reward_text' => trim((string) ($item['reward'] ?? '') . ' ' . (string) ($item['purpose'] ?? '')),
      ]);
    }
    if ($quest_id !== '' && isset($task_ids[$quest_id])) {
      $this->addSource($sources, $specs, [
        'type' => 'quest',
        'id' => $quest_id,
        'source' => 'quest',
        'path' => $path . '.quest_id',
        'task_id' => $quest_id,
        'objective_id' => '',
        'owner_id' => $item_id,
        'purpose' => trim((string) ($item['purpose'] ?? '')),
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $path,
        'legacy_item_id' => $item_id,
      ]);
    }
    foreach ($this->referenceList($item['prerequisite_ids'] ?? []) as $reference) {
      $this->addSource($sources, $specs, [
        'type' => 'item',
        'id' => $reference,
        'source' => 'prerequisite',
        'path' => $path . '.prerequisite_ids',
        'task_id' => $quest_id,
        'objective_id' => '',
        'owner_id' => $item_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $path,
      ]);
    }
    $scene_id = trim((string) ($item['scene_id'] ?? ''));
    if ($scene_id !== '') {
      $this->addSource($sources, $specs, [
        'type' => 'scene',
        'id' => $scene_id,
        'source' => 'scene',
        'path' => $path . '.scene_id',
        'task_id' => $quest_id,
        'objective_id' => '',
        'owner_id' => $item_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $path,
      ]);
    }
  }

  private function collectActorSpecDependencies(
    array $actor,
    int $index,
    array $specs,
    array &$sources,
  ): void {
    $actor_id = trim((string) ($actor['actor_id'] ?? ''));
    if ($actor_id === '') {
      return;
    }
    $path = 'objects.actors.generation_specs[' . $index . ']';
    $scene_id = trim((string) ($actor['scene_id'] ?? ''));
    if ($scene_id !== '') {
      $this->addSource($sources, $specs, [
        'type' => 'scene',
        'id' => $scene_id,
        'source' => 'scene',
        'path' => $path . '.scene_id',
        'task_id' => '',
        'objective_id' => '',
        'owner_id' => $actor_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $path,
        'runtime' => FALSE,
      ]);
    }
    foreach ((array) ($actor['affiliations'] ?? []) as $affiliation) {
      $institution_id = is_array($affiliation) ? trim((string) ($affiliation['institution_id'] ?? '')) : '';
      if ($institution_id === '') {
        continue;
      }
      $this->addSource($sources, $specs, [
        'type' => 'institution',
        'id' => $institution_id,
        'source' => 'actor',
        'path' => $path . '.affiliations',
        'task_id' => '',
        'objective_id' => '',
        'owner_id' => $actor_id,
        'purpose' => '',
        'required' => '',
        'demand' => 1,
        'exclusive_group' => $path,
        'runtime' => FALSE,
      ]);
    }
  }

  private function referenceList(mixed $raw): array {
    if (is_array($raw)) {
      return array_values(array_filter(array_map(
        static fn(mixed $value): string => trim((string) $value),
        $raw,
      ), static fn(string $value): bool => $value !== ''));
    }
    if (is_string($raw) && trim($raw) !== '') {
      return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $value): bool => $value !== ''));
    }
    return [];
  }

  private function addSource(array &$sources, array $specs, array $source): void {
    $id = $source['id'];
    if ($id === '') {
      return;
    }
    $spec = $specs[$source['type']][$id] ?? NULL;
    $source['draft_spec_present'] = $spec !== NULL;
    $source['draft_spec_path'] = $spec['path'] ?? NULL;
    $source['known_supply'] = $this->declaredSupply($source['type'], $spec['spec'] ?? NULL);
    $source['demand'] = max(0, (int) ($source['demand'] ?? 0));
    $source['demand_valid'] = (bool) ($source['demand_valid'] ?? TRUE);
    $source['required_count_candidate'] = $source['required_count_candidate'] ?? NULL;
    $source['legacy_item_id'] = $source['legacy_item_id'] ?? NULL;
    $source['reward_text'] = $source['reward_text'] ?? '';
    $source['runtime'] = (bool) ($source['runtime'] ?? TRUE);
    $source['identity'] = $source['identity'] ?? NULL;
    $source['runtime_spawn'] = (bool) ($source['runtime_spawn'] ?? TRUE);
    $source['supply_source'] = $source['supply_source'] ?? ($source['runtime'] ? 'runtime' : 'authored');
    $source['shared'] = (bool) ($source['shared'] ?? FALSE);
    if (!$source['demand_valid'] || $source['demand'] < 1) {
      $source['supply_status'] = 'invalid_demand';
    }
    elseif ($source['known_supply'] === NULL) {
      $source['supply_status'] = 'unknown';
    }
    else {
      $source['supply_status'] = $source['known_supply'] >= $source['demand'] ? 'sufficient' : 'shortfall';
    }
    $source['producer'] = self::PRODUCERS[$source['type']] ?? 'storyline';
    $sources[] = $source;
  }

  private function declaresActorCount(?array $spec): bool {
    if ($spec === NULL) {
      return FALSE;
    }
    $declared = $spec['quantity'] ?? $spec['squad'] ?? NULL;
    if (is_string($declared)) {
      $declared = ctype_digit(trim($declared)) ? (int) trim($declared) : NULL;
    }
    return is_int($declared) && $declared >= 1;
  }

  private function declaredSupply(string $type, ?array $spec): ?int {
    if ($spec === NULL) {
      return NULL;
    }
    if ($type === 'item') {
      $declared = $spec['quantity'] ?? NULL;
    }
    elseif ($type === 'actor') {
      $declared = $spec['quantity'] ?? $spec['squad'] ?? NULL;
    }
    else {
      return NULL;
    }
    if (!is_int($declared) && !(is_string($declared) && ctype_digit(trim($declared)))) {
      return NULL;
    }
    $count = (int) $declared;
    return $count >= 1 ? $count : NULL;
  }

  private function groupRequirements(array $sources, array $specs): array {
    $grouped = [];
    foreach ($sources as $source) {
      $key = $source['type'] . ':' . $source['id'];
      $grouped[$key] ??= [
        'type' => $source['type'],
        'id' => $source['id'],
        'key' => $key,
        'producer' => $source['producer'],
        'sources' => [],
        'paths' => [],
        'exclusive_demand' => [],
        'required_count' => 0,
      ];
      $grouped[$key]['sources'][] = [
        'source' => $source['source'],
        'path' => $source['path'],
        'task_id' => $source['task_id'],
        'objective_id' => $source['objective_id'],
        'owner_id' => $source['owner_id'],
        'purpose' => $source['purpose'],
        'required' => $source['required'],
        'demand' => $source['demand'],
        'demand_valid' => $source['demand_valid'],
        'known_supply' => $source['known_supply'],
        'supply_status' => $source['supply_status'],
        'draft_spec_present' => $source['draft_spec_present'],
        'draft_spec_path' => $source['draft_spec_path'],
        'legacy_item_id' => $source['legacy_item_id'],
        'reward_text' => $source['reward_text'],
        'runtime' => $source['runtime'],
        'identity' => $source['identity'],
        'runtime_spawn' => $source['runtime_spawn'],
        'supply_source' => $source['supply_source'],
        'shared' => $source['shared'],
      ];
      if (!in_array($source['path'], $grouped[$key]['paths'], TRUE)) {
        $grouped[$key]['paths'][] = $source['path'];
      }
      if ($source['demand'] > 0 && $source['runtime'] && $source['runtime_spawn']) {
        $group = $source['exclusive_group'];
        $grouped[$key]['exclusive_demand'][$group] = max(
          $grouped[$key]['exclusive_demand'][$group] ?? 0,
          $source['demand'],
        );
      }
      if ($source['type'] === 'item') {
        if ($source['source'] === 'objective') {
          $grouped[$key]['required_count'] = max(
            $grouped[$key]['required_count'],
            (int) ($source['required_count_candidate'] ?? 0),
          );
        }
      }
      elseif ($source['type'] === 'actor' && $source['demand'] > 0) {
        $grouped[$key]['required_count'] = max($grouped[$key]['required_count'], $source['demand']);
      }
    }

    $requirements = [];
    foreach ($grouped as $key => $requirement) {
      $runtime_required = array_sum($requirement['exclusive_demand']);
      $draft_present = $specs[$requirement['type']][$requirement['id']] ?? NULL;
      $draft_spec_present = $draft_present !== NULL;
      $canonical_version = NULL;
      if ($this->definitions !== NULL && in_array($requirement['type'], ['item', 'actor'], TRUE)) {
        $canonical_version = $this->definitions->currentVersion($requirement['type'], $requirement['id']);
      }
      $canonical = $canonical_version !== NULL && $canonical_version !== '';
      $state = $canonical
        ? 'canonical_realization'
        : ($draft_spec_present ? 'draft_spec_present' : 'missing_definition');
      $identity = NULL;
      $runtime_spawn = FALSE;
      $shared = FALSE;
      $supply_sources = [];
      $known_supply = NULL;
      foreach ($requirement['sources'] as $source) {
        if ($source['identity'] !== NULL) {
          $identity = $identity === 'distinct' || $source['identity'] === 'distinct'
            ? 'distinct'
            : 'interchangeable';
        }
        if ($source['runtime_spawn']) {
          $runtime_spawn = TRUE;
        }
        if ($source['shared']) {
          $shared = TRUE;
        }
        $supply_sources[$source['supply_source']] = TRUE;
        if ($known_supply === NULL && $source['known_supply'] !== NULL) {
          $known_supply = $source['known_supply'];
        }
      }
      $requirements[$key] = [
        'type' => $requirement['type'],
        'id' => $requirement['id'],
        'key' => $requirement['key'],
        'state' => $state,
        'identity' => $identity,
        'runtime_spawn' => $runtime_spawn,
        'shared' => $shared,
        'supply_sources' => array_keys($supply_sources),
        'known_supply' => $known_supply,
        'draft_spec_present' => $draft_spec_present,
        'draft_spec_path' => $draft_present['path'] ?? NULL,
        'canonical_version' => $canonical_version,
        'states' => [
          'missing_definition' => !$draft_spec_present && !$canonical,
          'draft_spec_present' => $draft_spec_present && !$canonical,
          'canonical_realization' => $canonical,
          'runtime_instances_required' => $runtime_required,
        ],
        'runtime_instances_required' => $runtime_required,
        'required_count' => $requirement['required_count'],
        'producer' => $requirement['producer'],
        'paths' => $requirement['paths'],
        'sources' => $requirement['sources'],
      ];
    }
    return $requirements;
  }

  private function collectSupplyFindings(array $requirements, array &$findings): void {
    foreach ($requirements as $requirement) {
      if ($requirement['type'] !== 'item') {
        continue;
      }
      $objective_sources = array_values(array_filter(
        $requirement['sources'],
        static fn(array $source): bool => $source['source'] === 'objective' && $source['runtime'] && $source['runtime_spawn'],
      ));
      if ($objective_sources === []) {
        continue;
      }
      $dependencies_snapshot = $this->buildItemDependencies([$requirement]);
      $dependency = $dependencies_snapshot[$requirement['id']] ?? NULL;
      if ($dependency === NULL) {
        continue;
      }
      if ($requirement['state'] === 'missing_definition') {
        $findings[] = [
          'code' => 'objective_item_spec_missing',
          'severity' => 'error',
          'message' => 'objective_item_spec_missing:' . $requirement['id'],
          'item_id' => $requirement['id'],
          'paths' => $dependency['referring_paths'],
          'identity' => $dependency['identity'],
          'demand' => $dependency['demand'],
          'create_action' => $dependency['create_action'],
        ];
      }
      foreach ($objective_sources as $source) {
        if (!$source['demand_valid'] || $source['demand'] < 1) {
          continue;
        }
        if ($source['known_supply'] === NULL) {
          $findings[] = [
            'code' => 'objective_item_quantity_unspecified',
            'severity' => 'warning',
            'message' => 'objective_item_quantity_unspecified:' . $requirement['id'] . ':' . $source['path'],
            'item_id' => $requirement['id'],
            'path' => $source['path'],
            'task_id' => $source['task_id'],
            'objective_id' => $source['objective_id'],
            'demand' => $source['demand'],
            'identity' => $requirement['identity'],
          ];
        }
        elseif ($source['known_supply'] < $source['demand']) {
          $findings[] = [
            'code' => 'objective_item_quantity_insufficient',
            'severity' => 'error',
            'message' => 'objective_item_quantity_insufficient:' . $requirement['id'] . ':' . $source['demand'] . ':' . $source['known_supply'],
            'item_id' => $requirement['id'],
            'path' => $source['path'],
            'task_id' => $source['task_id'],
            'objective_id' => $source['objective_id'],
            'demand' => $source['demand'],
            'known_supply' => $source['known_supply'],
            'identity' => $requirement['identity'],
          ];
        }
      }
    }
  }

  private function buildItemDependencies(array $requirements): array {
    $dependencies = [];
    foreach ($requirements as $requirement) {
      if ($requirement['type'] !== 'item') {
        continue;
      }
      $required_by = [];
      foreach ($requirement['sources'] as $source) {
        if ($source['source'] === 'objective') {
          $objective_key = $source['task_id'] . ':' . $source['objective_id'];
          $required_by[$objective_key] = [
            'item' => $requirement['id'],
            'task_id' => $source['task_id'],
            'objective_id' => $source['objective_id'],
            'required' => $source['required'],
            'source' => 'objective',
          ];
        }
        elseif ($source['source'] === 'quest' && $source['legacy_item_id'] !== NULL) {
          $quest_key = 'quest:' . $source['task_id'];
          $required_by[$quest_key] ??= [
            'task_id' => $source['task_id'],
            'objective_id' => '',
            'required' => '',
            'source' => 'quest',
          ];
        }
      }
      if ($required_by !== []) {
        $required_by_values = array_values($required_by);
        $demand = max(
          (int) $requirement['required_count'],
          (int) $requirement['runtime_instances_required'],
        );
        if ($demand < 1) {
          foreach ($required_by_values as $entry) {
            $raw = trim((string) ($entry['required'] ?? ''));
            if ($raw !== '' && ctype_digit($raw)) {
              $demand = max($demand, (int) $raw);
            }
          }
        }
        $first = $required_by_values[0];
        $statuses = array_values(array_unique(array_column($requirement['sources'], 'supply_status')));
        $supply_status = in_array('invalid_demand', $statuses, TRUE)
          ? 'invalid_demand'
          : (in_array('shortfall', $statuses, TRUE)
            ? 'shortfall'
            : (in_array('unknown', $statuses, TRUE) ? 'unknown' : 'sufficient'));
        $create_action = [
          'action' => 'create_item',
          'item_id' => $requirement['id'],
          'identity' => $requirement['identity'] ?? 'interchangeable',
          'demand' => $demand,
          'purpose' => '',
          'task_id' => $first['task_id'] ?? '',
          'objective_id' => $first['objective_id'] ?? '',
          'referring_path' => $requirement['paths'][0] ?? '',
          'required_by' => $required_by_values,
        ];
        $dependencies[$requirement['id']] = [
          'required_by' => $required_by_values,
          'required_count' => $requirement['required_count'],
          'demand' => $demand,
          'identity' => $requirement['identity'] ?? 'interchangeable',
          'runtime_spawn' => $requirement['runtime_spawn'] ?? FALSE,
          'shared' => $requirement['shared'] ?? FALSE,
          'supply_sources' => $requirement['supply_sources'] ?? [],
          'known_supply' => $requirement['known_supply'] ?? NULL,
          'supply_status' => $supply_status,
          'referring_paths' => $requirement['paths'] ?? [],
          'create_action' => $create_action,
        ];
      }
    }
    foreach ($requirements as $requirement) {
      if ($requirement['type'] !== 'quest') {
        continue;
      }
      foreach ($requirement['sources'] as $source) {
        if ($source['source'] !== 'quest' || $source['legacy_item_id'] === NULL) {
          continue;
        }
        $item_id = $source['legacy_item_id'];
        $existing = $dependencies[$item_id] ?? [
          'required_by' => [],
          'required_count' => 0,
          'demand' => 0,
          'identity' => 'interchangeable',
          'runtime_spawn' => TRUE,
          'shared' => FALSE,
          'supply_sources' => [],
          'known_supply' => NULL,
          'supply_status' => 'unknown',
          'referring_paths' => [],
          'create_action' => NULL,
        ];
        if (!empty($source['path']) && !in_array($source['path'], $existing['referring_paths'], TRUE)) {
          $existing['referring_paths'][] = $source['path'];
        }
        $quest_entry = [
          'task_id' => $source['task_id'],
          'objective_id' => '',
          'required' => '',
          'source' => 'quest',
        ];
        $has_quest = FALSE;
        foreach ($existing['required_by'] as $entry) {
          if (($entry['source'] ?? '') === 'quest' && ($entry['task_id'] ?? '') === $source['task_id']) {
            $has_quest = TRUE;
            break;
          }
        }
        if (!$has_quest) {
          $existing['required_by'][] = $quest_entry;
        }
        $existing['demand'] = max((int) $existing['demand'], 1);
        if ($existing['create_action'] === NULL) {
          $first = $existing['required_by'][0];
          $existing['create_action'] = [
            'action' => 'create_item',
            'item_id' => $item_id,
            'identity' => $existing['identity'],
            'demand' => $existing['demand'],
            'purpose' => '',
            'task_id' => $first['task_id'] ?? '',
            'objective_id' => $first['objective_id'] ?? '',
            'referring_path' => $existing['referring_paths'][0] ?? '',
            'required_by' => $existing['required_by'],
          ];
        }
        else {
          $existing['create_action']['demand'] = max((int) $existing['create_action']['demand'], $existing['demand']);
          $existing['create_action']['required_by'] = $existing['required_by'];
        }
        $dependencies[$item_id] = $existing;
      }
    }
    return $dependencies;
  }

  /**
   * Resolves each authored item's process-flow participation.
   *
   * Required items must resolve to a reachable acquisition or supply path and
   * a use node in the current process flow, with agreeing quest, scene,
   * chapter, and placement bindings. Optional unused items are N/A. Issues are
   * deterministic wiring errors or missing acquisition/use intent.
   *
   * @return array{items: array<string, array<string, mixed>>}
   */
  public function itemFlowFacts(array $payload): array {
    $projection = $this->project($payload);
    $requirements = is_array($projection['requirements'] ?? NULL) ? $projection['requirements'] : [];
    $dependencies = is_array($projection['item_dependencies'] ?? NULL) ? $projection['item_dependencies'] : [];
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];

    $tasks = [];
    $approaches = [];
    foreach ((array) ($flow['tasks'] ?? []) as $task) {
      if (!is_array($task)) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '') {
        continue;
      }
      if (!isset($tasks[$task_id])) {
        $tasks[$task_id] = $task;
      }
      foreach ((array) ($task['approaches'] ?? []) as $approach) {
        if (!is_array($approach)) {
          continue;
        }
        $approach_id = trim((string) ($approach['approach_id'] ?? ''));
        if ($approach_id !== '') {
          $approaches[$task_id . "\0" . $approach_id] = $approach;
        }
      }
    }

    $scene_rows = (array_key_exists('scenes', $flow) && is_array($flow['scenes']))
      ? $flow['scenes']
      : (array) ($flow['journal_entries'] ?? []);
    $scenes = [];
    foreach ($scene_rows as $scene) {
      if (!is_array($scene)) {
        continue;
      }
      $scene_id = trim((string) ($scene['scene_id'] ?? $scene['id'] ?? ''));
      if ($scene_id === '') {
        continue;
      }
      $scenes[$scene_id] = [
        'scene_id' => $scene_id,
        'chapter_id' => trim((string) ($scene['chapter_id'] ?? '')),
      ];
    }

    $chapters = [];
    foreach ((array) ($flow['chapters'] ?? []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? $chapter['id'] ?? ''));
      if ($chapter_id !== '') {
        $chapters[$chapter_id] = TRUE;
      }
    }

    $objective_rows = array_filter((array) ($flow['objectives'] ?? []), 'is_array');
    if ($objective_rows === []) {
      $objective_rows = array_filter((array) ($flow['objective_completion_criteria'] ?? []), 'is_array');
    }
    $objective_pairs = [];
    $objective_tasks = [];
    foreach ($objective_rows as $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '') {
        continue;
      }
      $task_id = trim((string) ($objective['task_id'] ?? $objective['quest_id'] ?? ''));
      if ($task_id !== '') {
        $objective_pairs[$task_id . "\0" . $objective_id] = TRUE;
      }
      $objective_tasks[$objective_id][$task_id] = TRUE;
    }

    $rooms = [];
    $dungeons = [];
    foreach ((array) ($objects['dungeons']['generation_specs'] ?? []) as $dungeon) {
      if (!is_array($dungeon)) {
        continue;
      }
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? $dungeon['id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeons[$dungeon_id] = $dungeon;
      }
    }
    foreach ((array) ($objects['rooms']['generation_specs'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? $room['id'] ?? ''));
      if ($room_id !== '') {
        $rooms[$room_id] = $room;
      }
    }

    $item_specs = [];
    $item_order = [];
    foreach ((array) ($objects['items']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $item_id = trim((string) ($spec['item_id'] ?? ''));
      if ($item_id === '' || isset($item_specs[$item_id])) {
        continue;
      }
      $item_specs[$item_id] = $spec;
      $item_order[] = $item_id;
    }

    $required = [];
    foreach ($item_order as $item_id) {
      $spec = $item_specs[$item_id];
      $requirement = $requirements['item:' . $item_id] ?? [];
      $is_required = FALSE;
      foreach ((array) ($requirement['sources'] ?? []) as $source) {
        if (!is_array($source)) {
          continue;
        }
        if (in_array(strtolower(trim((string) ($source['source'] ?? ''))), ['objective', 'quest', 'reward'], TRUE)) {
          $is_required = TRUE;
        }
      }
      foreach (['quest_id', 'scene_id', 'chapter_id', 'room_id', 'location_id'] as $field) {
        if (trim((string) ($spec[$field] ?? '')) !== '') {
          $is_required = TRUE;
        }
      }
      if (strtolower(trim((string) ($spec['acquisition'] ?? ''))) === 'reward'
        || trim((string) ($spec['reward'] ?? '')) !== ''
        || $this->referenceList($spec['prerequisite_ids'] ?? []) !== []) {
        $is_required = TRUE;
      }
      $dependency = $dependencies[$item_id] ?? [];
      if ((int) ($dependency['required_count'] ?? 0) > 0 || (array) ($dependency['required_by'] ?? []) !== []) {
        $is_required = TRUE;
      }
      $required[$item_id] = $is_required;
    }
    do {
      $changed = FALSE;
      foreach ($item_order as $item_id) {
        if (empty($required[$item_id])) {
          continue;
        }
        foreach ($this->referenceList($item_specs[$item_id]['prerequisite_ids'] ?? []) as $reference) {
          if (isset($item_specs[$reference]) && empty($required[$reference])) {
            $required[$reference] = TRUE;
            $changed = TRUE;
          }
        }
      }
    } while ($changed);

    $item_data = [];
    foreach ($item_order as $item_id) {
      $spec = $item_specs[$item_id];
      $requirement = is_array($requirements['item:' . $item_id] ?? NULL) ? $requirements['item:' . $item_id] : [];
      $sources = array_values(array_filter((array) ($requirement['sources'] ?? []), 'is_array'));
      $dependency = is_array($dependencies[$item_id] ?? NULL) ? $dependencies[$item_id] : [];
      $issues = [];
      $acquisition_paths = [];
      $use_nodes = [];
      $bound_task_ids = [];
      $objective_task_ids = [];

      $add_issue = static function (string $code, string $message, string $resolution) use (&$issues): void {
        foreach ($issues as $existing) {
          if (($existing['code'] ?? '') === $code && ($existing['message'] ?? '') === $message) {
            return;
          }
        }
        $issues[] = ['code' => $code, 'message' => $message, 'resolution' => $resolution];
      };
      $add_unique = static function (array &$list, array $entry): void {
        $key = json_encode($entry);
        foreach ($list as $existing) {
          if (json_encode($existing) === $key) {
            return;
          }
        }
        $list[] = $entry;
      };

      foreach ($sources as $source) {
        $source_type = strtolower(trim((string) ($source['source'] ?? '')));
        $path = (string) ($source['path'] ?? '');
        $task_id = trim((string) ($source['task_id'] ?? ''));
        $objective_id = trim((string) ($source['objective_id'] ?? ''));
        if ($source_type === 'objective') {
          if ($task_id === '' || !isset($tasks[$task_id])) {
            $add_issue('item_flow_task_unknown', sprintf("Item '%s' is referenced by an objective whose task '%s' is not in the current process flow.", $item_id, $task_id), 'automated');
          }
          elseif ($objective_id !== '' && !isset($objective_pairs[$task_id . "\0" . $objective_id])) {
            if (isset($objective_tasks[$objective_id])) {
              $add_issue('item_flow_objective_mismatch', sprintf("Objective '%s' referenced by item '%s' does not belong to task '%s'.", $objective_id, $item_id, $task_id), 'automated');
            }
            else {
              $add_issue('item_flow_objective_unknown', sprintf("Objective '%s' referenced by item '%s' is not in the current process flow.", $objective_id, $item_id), 'automated');
            }
          }
          else {
            $add_unique($use_nodes, [
              'type' => 'objective',
              'task_id' => $task_id,
              'objective_id' => $objective_id,
              'path' => $path,
            ]);
            $bound_task_ids[$task_id] = TRUE;
            $objective_task_ids[$task_id] = TRUE;
            if (!empty($source['runtime']) && !empty($source['runtime_spawn'])
              && ($source['demand_valid'] ?? TRUE) !== FALSE && (int) ($source['demand'] ?? 0) > 0) {
              $add_unique($acquisition_paths, ['type' => 'runtime_spawn', 'task_id' => $task_id, 'objective_id' => $objective_id, 'path' => $path]);
            }
          }
        }
        elseif ($source_type === 'quest') {
          if ($task_id === '' || !isset($tasks[$task_id])) {
            $add_issue('item_flow_task_unknown', sprintf("Item '%s' is bound to quest '%s', which is not in the current process flow.", $item_id, $task_id), 'automated');
          }
          else {
            $add_unique($use_nodes, ['type' => 'quest', 'task_id' => $task_id, 'path' => $path]);
            $bound_task_ids[$task_id] = TRUE;
          }
        }
        elseif ($source_type === 'reward') {
          $owner_id = trim((string) ($source['owner_id'] ?? ''));
          if (str_contains($path, '.approaches[')) {
            if ($task_id === '' || !isset($tasks[$task_id])) {
              $add_issue('item_flow_reward_task_unknown', sprintf("Item '%s' is rewarded by a task approach on unknown task '%s'.", $item_id, $task_id), 'automated');
            }
            elseif ($owner_id === '' || !isset($approaches[$task_id . "\0" . $owner_id])) {
              $add_issue('item_flow_reward_unknown', sprintf("Item '%s' is rewarded by approach '%s' on task '%s', which is not in the current process flow.", $item_id, $owner_id, $task_id), 'automated');
            }
            else {
              $add_unique($use_nodes, ['type' => 'reward', 'task_id' => $task_id, 'approach_id' => $owner_id, 'path' => $path]);
              $bound_task_ids[$task_id] = TRUE;
              $add_unique($acquisition_paths, ['type' => 'reward', 'task_id' => $task_id, 'approach_id' => $owner_id, 'path' => $path]);
            }
          }
          elseif ($task_id !== '' && !isset($tasks[$task_id])) {
            $add_issue('item_flow_quest_unknown', sprintf("Item '%s' names quest '%s', which is not in the current process flow.", $item_id, $task_id), 'automated');
          }
          else {
            $node = ['type' => 'reward', 'task_id' => $task_id, 'path' => $path];
            $add_unique($use_nodes, $node);
            if ($task_id !== '') {
              $bound_task_ids[$task_id] = TRUE;
            }
            $add_unique($acquisition_paths, ['type' => 'reward', 'task_id' => $task_id, 'path' => $path]);
          }
        }
        elseif ($source_type === 'prerequisite') {
          $owner_id = trim((string) ($source['owner_id'] ?? ''));
          if ($owner_id !== '' && $owner_id !== $item_id) {
            $add_unique($use_nodes, ['type' => 'prerequisite', 'owner_item_id' => $owner_id, 'path' => $path]);
          }
        }
      }

      $spec_quest = trim((string) ($spec['quest_id'] ?? ''));
      $spec_scene = trim((string) ($spec['scene_id'] ?? ''));
      $spec_chapter = trim((string) ($spec['chapter_id'] ?? ''));
      $room_ref = trim((string) ($spec['room_id'] ?? ''));
      $location_ref = trim((string) ($spec['location_id'] ?? ''));

      foreach ($this->referenceList($spec['prerequisite_ids'] ?? []) as $reference) {
        if (isset($item_specs[$reference])) {
          continue;
        }
        $target_requirement = is_array($requirements['item:' . $reference] ?? NULL) ? $requirements['item:' . $reference] : NULL;
        if ($target_requirement === NULL || in_array($target_requirement['state'] ?? '', ['missing_definition', 'unknown'], TRUE)) {
          $add_issue('item_flow_prerequisite_unknown', sprintf("Item '%s' requires prerequisite item '%s', which does not resolve to an item definition.", $item_id, $reference), 'automated');
        }
      }

      $spec_quest_valid = FALSE;
      if ($spec_quest !== '') {
        if (!isset($tasks[$spec_quest])) {
          $add_issue('item_flow_quest_unknown', sprintf("Item '%s' names quest '%s', which is not in the current process flow.", $item_id, $spec_quest), 'automated');
        }
        else {
          $spec_quest_valid = TRUE;
          $bound_task_ids[$spec_quest] = TRUE;
          $add_unique($use_nodes, ['type' => 'quest', 'task_id' => $spec_quest, 'path' => 'objects.items.generation_specs.' . $item_id . '.quest_id']);
        }
      }
      $spec_scene_valid = FALSE;
      if ($spec_scene !== '') {
        if (!isset($scenes[$spec_scene])) {
          $add_issue('item_flow_scene_unknown', sprintf("Item '%s' names scene '%s', which is not in the current process flow.", $item_id, $spec_scene), 'automated');
        }
        else {
          $spec_scene_valid = TRUE;
        }
      }
      $spec_chapter_valid = FALSE;
      if ($spec_chapter !== '') {
        if (!isset($chapters[$spec_chapter])) {
          $add_issue('item_flow_chapter_unknown', sprintf("Item '%s' names chapter '%s', which is not in the current process flow.", $item_id, $spec_chapter), 'automated');
        }
        else {
          $spec_chapter_valid = TRUE;
        }
      }

      if ($spec_quest_valid && $objective_task_ids !== [] && !isset($objective_task_ids[$spec_quest])) {
        $add_issue('item_flow_task_mismatch', sprintf("Item '%s' is bound to quest '%s' but its objective is used by task '%s'.", $item_id, $spec_quest, (string) array_key_first($objective_task_ids)), 'automated');
      }
      $scene_chapter = $spec_scene_valid ? (string) $scenes[$spec_scene]['chapter_id'] : '';
      foreach (array_keys($bound_task_ids) as $task_id) {
        $task = $tasks[$task_id];
        $task_scene = trim((string) ($task['scene_id'] ?? ''));
        $task_chapter = trim((string) ($task['chapter_id'] ?? ''));
        if ($task_chapter === '' && $task_scene !== '' && isset($scenes[$task_scene])) {
          $task_chapter = $scenes[$task_scene]['chapter_id'];
        }
        if ($spec_scene_valid && $task_scene !== '' && $task_scene !== $spec_scene) {
          $add_issue('item_flow_scene_mismatch', sprintf("Item '%s' is bound to scene '%s' but task '%s' belongs to scene '%s'.", $item_id, $spec_scene, $task_id, $task_scene), 'automated');
        }
        if ($spec_chapter_valid && $task_chapter !== '' && $task_chapter !== $spec_chapter) {
          $add_issue('item_flow_chapter_mismatch', sprintf("Item '%s' is bound to chapter '%s' but task '%s' belongs to chapter '%s'.", $item_id, $spec_chapter, $task_id, $task_chapter), 'automated');
        }
        if ($spec_scene_valid && $scene_chapter !== '' && $task_chapter !== '' && $scene_chapter !== $task_chapter) {
          $add_issue('item_flow_chapter_mismatch', sprintf("Item '%s' is bound to scene '%s' in chapter '%s' but task '%s' belongs to chapter '%s'.", $item_id, $spec_scene, $scene_chapter, $task_id, $task_chapter), 'automated');
        }
      }
      if ($spec_chapter_valid && $spec_scene_valid && $scene_chapter !== '' && $scene_chapter !== $spec_chapter) {
        $add_issue('item_flow_chapter_mismatch', sprintf("Item '%s' is bound to chapter '%s' but scene '%s' belongs to chapter '%s'.", $item_id, $spec_chapter, $spec_scene, $scene_chapter), 'automated');
      }

      $location = $room_ref !== '' ? $room_ref : $location_ref;
      $spatial_authored = $spec_scene !== '' || $location !== '' || $room_ref !== '' || $location_ref !== '';
      $placement_resolved = FALSE;
      if ($spatial_authored) {
        if ($location !== '') {
          if (isset($rooms[$location])) {
            $room = $rooms[$location];
            $room_dungeon = trim((string) ($room['dungeon_id'] ?? ''));
            $room_scene = trim((string) ($room['scene_id'] ?? ''));
            if ($room_dungeon !== '' && !isset($dungeons[$room_dungeon])) {
              $add_issue('item_placement_unknown', sprintf("Item '%s' is placed in room '%s', whose dungeon '%s' is not in this storyline.", $item_id, $location, $room_dungeon), 'automated');
            }
            elseif ($spec_scene_valid && $room_scene !== $spec_scene) {
              $add_issue('item_placement_unknown', sprintf("Item '%s' is placed in room '%s', which is not bound to scene '%s'.", $item_id, $location, $spec_scene), 'automated');
            }
            else {
              $placement_resolved = TRUE;
            }
          }
          elseif (isset($dungeons[$location])) {
            if ($spec_scene !== '') {
              $add_issue('item_placement_missing', sprintf("Item '%s' binds scene '%s' but its location '%s' is a dungeon with no room placement.", $item_id, $spec_scene, $location), 'automated');
            }
            else {
              $placement_resolved = TRUE;
            }
          }
          else {
            $add_issue('item_placement_unknown', sprintf("Item '%s' is placed at '%s', which is not a room or dungeon of this storyline.", $item_id, $location), 'automated');
          }
        }
        if ($spec_scene !== '' && $location === '' && $spec_scene_valid) {
          foreach ($rooms as $room) {
            $room_dungeon = trim((string) ($room['dungeon_id'] ?? ''));
            if ($room_dungeon !== '' && !isset($dungeons[$room_dungeon])) {
              continue;
            }
            if (trim((string) ($room['scene_id'] ?? '')) === $spec_scene) {
              $placement_resolved = TRUE;
              break;
            }
          }
          if (!$placement_resolved) {
            $add_issue('item_placement_missing', sprintf("Item '%s' binds scene '%s' but no reachable room is bound to that scene.", $item_id, $spec_scene), 'automated');
          }
        }
        elseif ($spec_scene === '' && $location === '') {
          foreach ($rooms as $room) {
            $room_dungeon = trim((string) ($room['dungeon_id'] ?? ''));
            if ($room_dungeon === '' || isset($dungeons[$room_dungeon])) {
              $placement_resolved = TRUE;
              break;
            }
          }
          if (!$placement_resolved) {
            $add_issue('item_placement_missing', sprintf("Item '%s' has no reachable room placement in this storyline.", $item_id), 'automated');
          }
        }
      }

      $known_supply = $requirement['known_supply'] ?? ($dependency['known_supply'] ?? NULL);
      $demand = (int) ($dependency['demand'] ?? 0);
      if ($demand <= 0) {
        foreach ($sources as $source) {
          $source_demand = (int) ($source['demand'] ?? 0);
          if ($source_demand > $demand) {
            $demand = $source_demand;
          }
        }
      }
      if ($demand <= 0) {
        $demand = (int) ($requirement['required_count'] ?? 0);
      }
      if ($demand <= 0) {
        $demand = 1;
      }
      $supply_status = $dependency['supply_status'] ?? NULL;
      $has_invalid_demand = FALSE;
      $has_shortfall = FALSE;
      foreach ($sources as $source) {
        $status = strtolower(trim((string) ($source['supply_status'] ?? '')));
        if ($status === 'invalid_demand') {
          $has_invalid_demand = TRUE;
        }
        if ($status === 'shortfall') {
          $has_shortfall = TRUE;
        }
      }
      if ($supply_status === NULL && $sources !== []) {
        $statuses = [];
        foreach ($sources as $source) {
          $status = strtolower(trim((string) ($source['supply_status'] ?? '')));
          if ($status !== '') {
            $statuses[$status] = TRUE;
          }
        }
        foreach (['invalid_demand', 'shortfall', 'unknown', 'sufficient'] as $candidate) {
          if (isset($statuses[$candidate])) {
            $supply_status = $candidate;
            break;
          }
        }
      }
      if ($has_invalid_demand) {
        $add_issue('item_flow_demand_invalid', sprintf("Item '%s' has an invalid flow demand.", $item_id), 'automated');
      }
      if ($known_supply !== NULL) {
        if ($has_shortfall || ((int) $known_supply > 0 && $demand > 0 && (int) $known_supply < $demand)) {
          $add_issue('item_flow_supply_shortfall', sprintf("Item '%s' supply path provides %d but the process flow requires %d.", $item_id, (int) $known_supply, $demand), 'creative');
        }
        elseif ((int) $known_supply >= max(1, $demand)) {
          $add_unique($acquisition_paths, ['type' => 'authored_supply', 'known_supply' => (int) $known_supply, 'demand' => $demand]);
        }
      }

      $item_data[$item_id] = [
        'spec' => $spec,
        'requirement' => $requirement,
        'dependency' => $dependency,
        'issues' => $issues,
        'acquisition_paths' => $acquisition_paths,
        'use_nodes' => $use_nodes,
        'supply' => [
          'status' => $supply_status,
          'known_supply' => $known_supply,
          'demand' => $demand,
          'required_count' => (int) ($dependency['required_count'] ?? 0),
          'runtime_spawn' => (bool) ($dependency['runtime_spawn'] ?? FALSE),
          'identity' => (string) ($dependency['identity'] ?? 'interchangeable'),
          'shared' => (bool) ($dependency['shared'] ?? FALSE),
          'required_by' => array_values((array) ($dependency['required_by'] ?? [])),
          'referring_paths' => array_values((array) ($dependency['referring_paths'] ?? [])),
        ],
        'bound_task_ids' => array_keys($bound_task_ids),
        'placement_resolved' => $placement_resolved,
        'spatial_authored' => $spatial_authored,
      ];
    }

    $facts = [];
    foreach ($item_order as $item_id) {
      $data = $item_data[$item_id];
      $issues = $data['issues'];
      $is_required = !empty($required[$item_id]);
      if ($is_required) {
        if ($data['acquisition_paths'] === []) {
          $issues[] = [
            'code' => 'item_flow_acquisition_missing',
            'message' => sprintf("Item '%s' is required by the storyline flow but has no reachable acquisition or supply path. Define how the party obtains it.", $item_id),
            'resolution' => 'creative',
          ];
        }
        if ($data['use_nodes'] === []) {
          $issues[] = [
            'code' => 'item_flow_use_missing',
            'message' => sprintf("Item '%s' is required but no process-flow task, objective, or reward uses it. Define where it is used in the flow.", $item_id),
            'resolution' => 'creative',
          ];
        }
      }
      $spec = $data['spec'];
      $state = !$is_required ? 'na' : ($issues === [] ? 'pass' : 'fail');
      $resolution = NULL;
      if ($issues !== []) {
        $resolution = 'creative';
        foreach ($issues as $issue) {
          if (($issue['resolution'] ?? '') === 'automated') {
            $resolution = 'automated';
            break;
          }
        }
      }
      $detail = match ($state) {
        'na' => 'No storyline process flow uses this item yet.',
        'pass' => 'Item resolves to an acquisition or supply path and a process-flow use node.',
        default => (string) $issues[0]['message'],
      };
      $facts[$item_id] = [
        'item_id' => $item_id,
        'purpose' => trim((string) ($spec['purpose'] ?? '')),
        'required' => $is_required,
        'state' => $state,
        'detail' => $detail,
        'resolution' => $resolution,
        'acquisition_paths' => $data['acquisition_paths'],
        'use_nodes' => $data['use_nodes'],
        'issues' => $issues,
        'binding' => [
          'quest_id' => trim((string) ($spec['quest_id'] ?? '')),
          'scene_id' => trim((string) ($spec['scene_id'] ?? '')),
          'chapter_id' => trim((string) ($spec['chapter_id'] ?? '')),
          'task_ids' => $data['bound_task_ids'],
        ],
        'spatial' => [
          'scene_id' => trim((string) ($spec['scene_id'] ?? '')),
          'room_id' => trim((string) ($spec['room_id'] ?? '')),
          'location_id' => trim((string) ($spec['location_id'] ?? '')),
          'authored' => (bool) ($data['spatial_authored'] ?? FALSE),
          'resolved' => (bool) ($data['placement_resolved'] ?? FALSE),
        ],
        'supply' => $data['supply'],
        'required_by' => $data['supply']['required_by'],
        'required_count' => $data['supply']['required_count'],
        'known_supply' => $data['supply']['known_supply'],
        'demand' => $data['supply']['demand'],
      ];
    }

    return ['items' => $facts];
  }

}
