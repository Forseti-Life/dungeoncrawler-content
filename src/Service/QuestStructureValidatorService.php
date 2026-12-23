<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;

/**
 * Structural validation for storyline authoring drafts.
 *
 * This service is deliberately stateless: it never persists anything and is
 * safe to instantiate in tests without a container or database. Runtime
 * CRUD flows do not call it; it exists for gate checks, publish/stage-two
 * gates and storyline build/generation jobs.
 */
class QuestStructureValidatorService {

  private const VALIDATION_PROFILES = ['editing', 'publish', 'publication', 'stage2'];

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

  private const ALLOWED_QUEST_TYPES = ['module_story'];

  private const PREREQUISITE_KEYS = ['level_min', 'level_max', 'completed_quests', 'reputation', 'items'];

  private const REWARD_KEYS = ['xp', 'gold', 'items', 'reputation'];

  private const STORY_IMPACT_KEYS = ['world_state_changes', 'faction_standing_changes', 'reputation_changes'];

  private const APPROACH_VISIBILITIES = ['known', 'discoverable', 'secret'];

  private const SCENE_TRIGGER_FALLBACK = [
    'storyline_entry',
    'previous_scene_complete',
    'task_completed',
    'room_entered',
    'player_choice',
    'timer',
    'gm_manual',
  ];

  private const BRANCH_TRIGGER_TYPES = [
    'player_choice',
    'action',
    'objective_result',
    'skill_result',
    'actor_state',
    'environment_state',
    'item_state',
    'timer',
    'gm_decision',
  ];

  private const ITEM_TYPES = ['collect', 'gather', 'acquire', 'retrieve', 'deliver', 'item'];

  /**
   * Cached objective type definitions keyed by canonical type.
   */
  private ?array $objectiveDefinitions = NULL;

  /**
   * Cached alias map.
   */
  private ?array $objectiveAliases = NULL;

  private ?array $sceneTriggerTypes = NULL;

  private ?array $reservedWords = NULL;

  public function __construct(
    protected ?CanonicalCatalogService $catalog = NULL,
    protected ?ObjectiveTypeService $objectiveTypes = NULL,
    protected ?CanonicalDefinitionService $definitions = NULL,
    protected ?StorylineDraftIdIntegrityService $idIntegrity = NULL,
    protected ?QuestDependencyProjectionService $dependencies = NULL,
  ) {}

  /**
   * Compute deterministic validation bindings for a draft payload.
   */
  public function bindings(array $draft): array {
    [$payload, $revision] = $this->normalizeInput($draft);

    $catalog = [];
    foreach ([CanonicalCatalogService::SET_OBJECTIVE_TYPES, CanonicalCatalogService::SET_RESERVED_IDS] as $set_key) {
      $set = $this->catalogSet($set_key);
      if ($set !== NULL) {
        $catalog[$set_key] = [
          'set_version' => (string) ($set['set_version'] ?? ''),
          'source_hash' => (string) ($set['source_hash'] ?? ''),
        ];
      }
    }

    $linked = [
      'dependencies' => [],
      'actors' => [],
      'items' => [],
    ];

    if (isset($payload['dependencies']) && is_array($payload['dependencies'])) {
      foreach ($payload['dependencies'] as $dependency) {
        if (is_array($dependency)) {
          $linked['dependencies'][] = $this->canonicalize($dependency);
        }
      }
      usort($linked['dependencies'], static fn(array $a, array $b): int => json_encode($a) <=> json_encode($b));
    }

    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];

    $actors = $this->extractObjectRows($objects['actors'] ?? [], ['generation_specs']);
    foreach ($actors as $actor) {
      if (!is_array($actor)) {
        continue;
      }
      $actor_id = trim((string) ($actor['actor_id'] ?? $actor['contact_id'] ?? $actor['id'] ?? ''));
      if ($actor_id === '') {
        continue;
      }
      $entry = [];
      foreach (['character_id', 'character_sheet_revision', 'character_sheet_spec_hash'] as $key) {
        if (array_key_exists($key, $actor)) {
          $entry[$key] = $actor[$key];
        }
      }
      if ($this->definitions !== NULL) {
        try {
          $version = $this->definitions->currentVersion('actor', $actor_id);
          if (is_string($version) && $version !== '') {
            $entry['current_version'] = $version;
          }
        }
        catch (\Throwable) {
          // Definition source unavailable in this context.
        }
      }
      $linked['actors'][$actor_id] = $this->canonicalize($entry);
    }
    ksort($linked['actors']);

    $items = $this->extractObjectRows($objects['items'] ?? [], ['generation_specs']);
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $item_id = trim((string) ($item['item_id'] ?? $item['id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $entry = [];
      if ($this->definitions !== NULL) {
        try {
          $version = $this->definitions->currentVersion('item', $item_id);
          if (is_string($version) && $version !== '') {
            $entry['current_version'] = $version;
          }
        }
        catch (\Throwable) {
          // Definition source unavailable in this context.
        }
      }
      $linked['items'][$item_id] = $this->canonicalize($entry);
    }
    ksort($linked['items']);

    return [
      'catalog' => $catalog,
      'linked_sources' => $linked,
      'draft_revision' => $revision,
      'draft_payload_hash' => hash('sha256', json_encode($this->canonicalize($payload)) ?: serialize($payload)),
    ];
  }

  /**
   * Validate a draft and return findings plus playability metrics.
   */
  public function validateDraft(array $draft, string $profile = 'editing'): array {
    $profile = in_array($profile, self::VALIDATION_PROFILES, TRUE) ? $profile : trim($profile);
    [$payload, $revision] = $this->normalizeInput($draft);

    $findings = $this->evaluate($payload, $profile);
    $errors = array_values(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'error'));
    $warnings = array_values(array_filter($findings, static fn(array $f): bool => ($f['severity'] ?? '') === 'warning'));

    $playability = $this->playabilityFromEvaluation($payload, $findings);

    return [
      'profile' => $profile,
      'valid' => $errors === [],
      'errors' => $errors,
      'warnings' => $warnings,
      'findings' => $findings,
      'error_count' => count($errors),
      'warning_count' => count($warnings),
      'bindings' => $this->bindings($draft),
      'playable_tasks' => $playability['playable_tasks'],
      'task_playability' => $playability['task_playability'],
      'completeness_percent' => $playability['completeness_percent'],
    ];
  }

  /**
   * Return IDs of tasks that are fully authored and playable.
   */
  public function playableTasks(array $draft): array {
    $playability = $this->taskPlayability($draft);
    $result = [];
    foreach ($playability as $task_id => $entry) {
      if (!empty($entry['playable'])) {
        $result[] = (string) $task_id;
      }
    }
    return $result;
  }

  /**
   * Per-task playability details keyed by task ID.
   */
  public function taskPlayability(array $draft): array {
    [$payload] = $this->normalizeInput($draft);
    $findings = $this->evaluate($payload, 'editing');
    return $this->playabilityFromEvaluation($payload, $findings)['task_playability'];
  }

  /**
   * Unwrap wrapper-shaped drafts into payload + revision.
   *
   * @return array{0: array, 1: int}
   */
  private function normalizeInput(array $draft): array {
    if (isset($draft['payload']) && is_array($draft['payload']) && !isset($draft['process_flow'])) {
      $payload = $draft['payload'];
      $revision = isset($draft['revision']) ? (int) $draft['revision'] : (int) ($payload['revision'] ?? 0);
      return [$payload, $revision];
    }
    $revision = isset($draft['revision']) ? (int) $draft['revision'] : 0;
    return [$draft, $revision];
  }

  private function canonicalize(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (array_is_list($value)) {
      return array_map(fn($item) => $this->canonicalize($item), $value);
    }
    ksort($value);
    foreach ($value as $key => $item) {
      $value[$key] = $this->canonicalize($item);
    }
    return $value;
  }

  private function catalogSet(string $set_key): ?array {
    if (!$this->catalog instanceof CanonicalCatalogService) {
      return NULL;
    }
    try {
      $set = $this->catalog->set($set_key);
      return is_array($set) ? $set : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Collect object rows from a container that may be a spec bag or list.
   */
  private function extractObjectRows(mixed $container, array $spec_keys): array {
    if (!is_array($container)) {
      return [];
    }
    foreach ($spec_keys as $key) {
      if (isset($container[$key]) && is_array($container[$key])) {
        $rows = $container[$key];
        if (!array_is_list($rows)) {
          $rows = [$rows];
        }
        return array_values(array_filter($rows, 'is_array'));
      }
    }
    if (array_is_list($container)) {
      return array_values(array_filter($container, 'is_array'));
    }
    if ($container === []) {
      return [];
    }
    $first = reset($container);
    if (is_array($first)) {
      // Associative map of id => spec.
      return array_values(array_filter($container, 'is_array'));
    }
    return [$container];
  }

  private function collectIds(mixed $rows, array $keys): array {
    $ids = [];
    if (!is_array($rows)) {
      return $ids;
    }
    if (isset($rows['generation_specs']) && is_array($rows['generation_specs'])) {
      $rows = $rows['generation_specs'];
    }
    if (!array_is_list($rows)) {
      $rows = [$rows];
    }
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      foreach ($keys as $key) {
        if (isset($row[$key]) && (is_string($row[$key]) || is_int($row[$key])) && trim((string) $row[$key]) !== '') {
          $ids[] = trim((string) $row[$key]);
        }
      }
    }
    return array_values(array_unique($ids));
  }

  private function objectiveRegistry(): array {
    if ($this->objectiveDefinitions !== NULL && $this->objectiveAliases !== NULL) {
      return [$this->objectiveDefinitions, $this->objectiveAliases];
    }

    $definitions = [];
    $aliases = [];
    if ($this->objectiveTypes instanceof ObjectiveTypeService) {
      try {
        foreach ($this->objectiveTypes->getObjectiveTypeOptions() as $option) {
          $type = strtolower(trim((string) ($option['type'] ?? '')));
          if ($type === '') {
            continue;
          }
          $definitions[$type] = $option;
          foreach ((array) ($option['aliases'] ?? []) as $alias) {
            $alias = strtolower(trim((string) $alias));
            if ($alias !== '') {
              $aliases[$alias] = $type;
            }
          }
        }
      }
      catch (\Throwable) {
        $definitions = [];
        $aliases = [];
      }
    }

    if ($definitions === []) {
      $definitions = $this->fallbackObjectiveDefinitions();
      foreach ($definitions as $type => $definition) {
        foreach ((array) ($definition['aliases'] ?? []) as $alias) {
          $aliases[strtolower((string) $alias)] = $type;
        }
      }
    }

    $this->objectiveDefinitions = $definitions;
    $this->objectiveAliases = $aliases;
    return [$definitions, $aliases];
  }

  private function fallbackObjectiveDefinitions(): array {
    return [
      'collect' => [
        'type' => 'collect',
        'aliases' => ['gather', 'acquire', 'retrieve', 'deliver', 'item'],
        'required_fields' => ['objective_id', 'description', 'item'],
        'optional_fields' => ['current', 'target_count', 'completion_criteria', 'children'],
        'target_fields' => ['item'],
        'status_check' => ['mode' => 'count', 'metric' => 'current', 'target_field' => 'target_count'],
      ],
      'kill' => [
        'type' => 'kill',
        'aliases' => ['defeat', 'slay'],
        'required_fields' => ['objective_id', 'description', 'target'],
        'optional_fields' => ['current', 'target_count', 'completion_criteria', 'children'],
        'target_fields' => ['target'],
        'status_check' => ['mode' => 'count', 'metric' => 'current', 'target_field' => 'target_count'],
      ],
      'investigate' => [
        'type' => 'investigate',
        'aliases' => ['clue', 'search'],
        'required_fields' => ['objective_id', 'description', 'target'],
        'optional_fields' => ['current', 'target_count', 'location', 'location_id', 'discovered', 'completion_criteria', 'children'],
        'target_fields' => ['target', 'location', 'location_id'],
        'status_check' => ['mode' => 'count', 'metric' => 'current', 'target_field' => 'target_count'],
      ],
      'explore' => [
        'type' => 'explore',
        'aliases' => ['travel'],
        'required_fields' => ['objective_id', 'description', 'location'],
        'optional_fields' => ['discovered', 'completion_criteria', 'children'],
        'status_check' => ['mode' => 'flag', 'metric' => 'discovered'],
      ],
      'escort' => [
        'type' => 'escort',
        'aliases' => ['deliver'],
        'required_fields' => ['objective_id', 'description', 'destination'],
        'optional_fields' => ['npc_id', 'npc_ref', 'target', 'arrived', 'path_encounters', 'completion_criteria', 'children'],
        'status_check' => ['mode' => 'flag', 'metric' => 'arrived'],
      ],
      'interact' => [
        'type' => 'interact',
        'aliases' => ['talk', 'use'],
        'required_fields' => ['objective_id', 'description', 'target'],
        'optional_fields' => ['completed', 'requires_check', 'completion_criteria', 'children'],
        'status_check' => ['mode' => 'flag', 'metric' => 'completed'],
      ],
      'composite' => [
        'type' => 'composite',
        'aliases' => ['objective', 'group'],
        'required_fields' => ['objective_id', 'description', 'children'],
        'optional_fields' => ['completion_criteria', 'completed'],
        'status_check' => ['mode' => 'all_children'],
      ],
    ];
  }

  private function sceneTriggerTypeList(): array {
    if ($this->sceneTriggerTypes !== NULL) {
      return $this->sceneTriggerTypes;
    }
    $types = [];
    if ($this->catalog instanceof CanonicalCatalogService) {
      try {
        foreach ($this->catalog->entries('scene_trigger_types', TRUE) as $entry) {
          $payload = is_array($entry['payload'] ?? NULL) ? $entry['payload'] : [];
          $type = trim((string) ($payload['type'] ?? $payload['trigger_type'] ?? $entry['entry_key'] ?? ''));
          if ($type !== '') {
            $types[] = $type;
          }
        }
      }
      catch (\Throwable) {
        $types = [];
      }
    }
    $this->sceneTriggerTypes = $types !== [] ? array_values(array_unique($types)) : self::SCENE_TRIGGER_FALLBACK;
    return $this->sceneTriggerTypes;
  }

  private function reservedWordList(): array {
    if ($this->reservedWords !== NULL) {
      return $this->reservedWords;
    }
    $words = [];
    if ($this->catalog instanceof CanonicalCatalogService) {
      try {
        foreach ($this->catalog->entries(CanonicalCatalogService::SET_RESERVED_IDS, TRUE) as $entry) {
          $payload = is_array($entry['payload'] ?? NULL) ? $entry['payload'] : [];
          $word = trim((string) ($payload['word'] ?? ''));
          if ($word !== '') {
            $words[] = strtolower($word);
          }
        }
      }
      catch (\Throwable) {
        $words = [];
      }
    }
    $this->reservedWords = array_values(array_unique($words));
    return $this->reservedWords;
  }

  private function finding(string $code, string $severity, string $path, string $message, string $type = 'storyline', string $id = '', ?array $actions = NULL): array {
    $finding = [
      'code' => $code,
      'severity' => $severity,
      'path' => $path,
      'message' => $message,
      'object_ref' => [
        'type' => $type,
        'id' => $id,
      ],
    ];
    if ($actions !== NULL && $actions !== []) {
      $finding['actions'] = $actions;
    }
    return $finding;
  }

  private function add(array &$findings, array $finding): void {
    $findings[] = $finding;
  }

  /**
   * Run all structural checks and return deduplicated findings.
   */
  private function evaluate(array $payload, string $profile): array {
    $findings = [];
    $pf = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];

    $tasks = array_values(array_filter(is_array($pf['tasks'] ?? NULL) ? $pf['tasks'] : [], 'is_array'));
    $taskById = [];
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id !== '' && !isset($taskById[$task_id])) {
        $taskById[$task_id] = $task;
      }
    }

    $objectives_key = (!empty($pf['objectives']) && is_array($pf['objectives']))
      ? 'objectives'
      : 'objective_completion_criteria';
    $objective_rows = array_values(array_filter(is_array($pf[$objectives_key] ?? NULL) ? $pf[$objectives_key] : [], 'is_array'));
    $objectiveById = [];
    foreach ($objective_rows as $row) {
      $objective_id = trim((string) ($row['objective_id'] ?? ''));
      if ($objective_id !== '' && !isset($objectiveById[$objective_id])) {
        $objectiveById[$objective_id] = $row;
      }
    }

    $scenes = array_values(array_filter(is_array($pf['journal_entries'] ?? NULL) ? $pf['journal_entries'] : [], 'is_array'));
    $sceneIds = [];
    foreach ($scenes as $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id !== '') {
        $sceneIds[$scene_id] = TRUE;
      }
    }

    $explicit_chapters = [];
    $chapter_source = NULL;
    if (isset($payload['chapters']) && is_array($payload['chapters'])) {
      $chapter_source = $payload['chapters'];
    }
    elseif (isset($pf['chapters']) && is_array($pf['chapters'])) {
      $chapter_source = $pf['chapters'];
    }
    if (is_array($chapter_source)) {
      foreach ($chapter_source as $chapter) {
        if (!is_array($chapter)) {
          continue;
        }
        $chapter_id = trim((string) ($chapter['chapter_id'] ?? $chapter['id'] ?? ''));
        if ($chapter_id !== '') {
          $explicit_chapters[$chapter_id] = $chapter;
        }
      }
    }

    $implied_chapters = [];
    foreach ($scenes as $scene) {
      $cid = trim((string) ($scene['chapter_id'] ?? ''));
      if ($cid !== '' && !isset($implied_chapters[$cid])) {
        $implied_chapters[$cid] = TRUE;
      }
    }
    foreach ($tasks as $task) {
      $cid = trim((string) ($task['chapter_id'] ?? ''));
      if ($cid !== '' && !isset($implied_chapters[$cid])) {
        $implied_chapters[$cid] = TRUE;
      }
    }
    $chapterIds = array_unique(array_merge(array_keys($explicit_chapters), array_keys($implied_chapters)));

    $item_ids = [];
    $item_supply = [];
    $items_container = $objects['items'] ?? [];
    $item_rows = $this->extractObjectRows($items_container, ['generation_specs']);
    if (is_array($items_container) && !isset($items_container['generation_specs']) && !array_is_list($items_container)) {
      foreach ($items_container as $key => $value) {
        if (is_array($value) && !isset($value['item_id']) && !isset($value['id']) && (is_string($key))) {
          $value['item_id'] = $key;
          $item_rows[] = $value;
        }
      }
    }
    foreach ($item_rows as $row) {
      $item_id = trim((string) ($row['item_id'] ?? $row['id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $item_ids[$item_id] = TRUE;
      $supply = NULL;
      foreach (['quantity', 'supply', 'available_quantity', 'count'] as $key) {
        if (array_key_exists($key, $row)) {
          $supply = $this->parseCount($row[$key]);
          break;
        }
      }
      if ($supply !== NULL) {
        $item_supply[$item_id] = ($item_supply[$item_id] ?? 0) + $supply;
      }
      elseif (!array_key_exists($item_id, $item_supply)) {
        $item_supply[$item_id] = NULL;
      }
    }
    if ($this->catalog instanceof CanonicalCatalogService) {
      try {
        foreach ($this->catalog->entries('items', TRUE) as $entry) {
          $entry_id = trim((string) ($entry['entry_key'] ?? ($entry['payload']['item_id'] ?? '')));
          if ($entry_id !== '') {
            $item_ids[$entry_id] = TRUE;
          }
        }
      }
      catch (\Throwable) {
        // Catalog items unavailable.
      }
    }

    $actor_ids = [];
    $actor_rows = $this->extractObjectRows($objects['actors'] ?? [], ['generation_specs']);
    if (is_array($objects['actors'] ?? NULL) && !isset($objects['actors']['generation_specs'])) {
      foreach ($this->extractObjectRows($objects['actors'], []) as $row) {
        $actor_rows[] = $row;
      }
    }
    foreach ($actor_rows as $row) {
      foreach (['actor_id', 'contact_id', 'id'] as $key) {
        $id = trim((string) ($row[$key] ?? ''));
        if ($id !== '') {
          $actor_ids[$id] = TRUE;
        }
      }
    }

    $room_ids = [];
    $room_rows = $this->extractObjectRows($objects['rooms'] ?? [], ['generation_specs']);
    foreach ($room_rows as $row) {
      foreach (['room_id', 'id'] as $key) {
        $id = trim((string) ($row[$key] ?? ''));
        if ($id !== '') {
          $room_ids[$id] = TRUE;
        }
      }
    }
    $location_ids = $room_ids;
    foreach ($scenes as $scene) {
      foreach ((array) ($scene['room_ids'] ?? []) as $rid) {
        if (is_string($rid) && trim($rid) !== '') {
          $room_ids[trim($rid)] = TRUE;
          $location_ids[trim($rid)] = TRUE;
        }
      }
      $sid = trim((string) ($scene['scene_id'] ?? ''));
      if ($sid !== '') {
        $location_ids[$sid] = TRUE;
      }
    }
    foreach (['locations', 'dungeons'] as $container_key) {
      if (!isset($objects[$container_key]) || !is_array($objects[$container_key])) {
        continue;
      }
      foreach ($this->collectIds($objects[$container_key], ['location_id', 'room_id', 'dungeon_id', 'id']) as $id) {
        $location_ids[$id] = TRUE;
      }
    }
    foreach (['locations', 'dungeons'] as $container_key) {
      if (!isset($payload[$container_key]) || !is_array($payload[$container_key])) {
        continue;
      }
      foreach ($this->collectIds($payload[$container_key], ['location_id', 'room_id', 'dungeon_id', 'id']) as $id) {
        $location_ids[$id] = TRUE;
      }
    }

    $institution_ids = [];
    foreach (['institutions'] as $key) {
      foreach ([$objects[$key] ?? [], $payload[$key] ?? []] as $container) {
        foreach ($this->collectIds($container, ['institution_id', 'name', 'id']) as $id) {
          $institution_ids[$id] = TRUE;
        }
      }
    }
    $faction_ids = [];
    foreach (['factions'] as $key) {
      foreach ([$objects[$key] ?? [], $payload[$key] ?? []] as $container) {
        foreach ($this->collectIds($container, ['faction_id', 'id', 'name']) as $id) {
          $faction_ids[$id] = TRUE;
        }
      }
    }
    foreach ($actor_rows as $row) {
      foreach (['faction_id', 'faction'] as $key) {
        if (isset($row[$key]) && is_string($row[$key]) && trim($row[$key]) !== '') {
          $faction_ids[trim($row[$key])] = TRUE;
        }
      }
      foreach ((array) ($row['affiliations'] ?? []) as $affiliation) {
        if (is_string($affiliation) && trim($affiliation) !== '') {
          $faction_ids[trim($affiliation)] = TRUE;
        }
        elseif (is_array($affiliation)) {
          foreach (['faction_id', 'faction', 'id', 'name'] as $key) {
            if (isset($affiliation[$key]) && is_string($affiliation[$key]) && trim($affiliation[$key]) !== '') {
              $faction_ids[trim($affiliation[$key])] = TRUE;
            }
          }
        }
      }
    }

    $conflict_ids = [];
    foreach ((array) ($pf['conflicts'] ?? []) as $conflict) {
      if (!is_array($conflict)) {
        continue;
      }
      $cid = trim((string) ($conflict['conflict_id'] ?? ''));
      if ($cid !== '') {
        $conflict_ids[$cid] = TRUE;
      }
    }

    $branchChoices = array_values(array_filter(is_array($pf['branch_choices'] ?? NULL) ? $pf['branch_choices'] : [], 'is_array'));
    $choice_ids = [];
    foreach ($branchChoices as $choice) {
      foreach (['decision_id', 'choice_id'] as $key) {
        $cid = trim((string) ($choice[$key] ?? ''));
        if ($cid !== '') {
          $choice_ids[$cid] = TRUE;
        }
      }
    }

    $knownIds = [];
    foreach ([$taskById, $objectiveById, $sceneIds, $actor_ids, $item_ids, $room_ids, $location_ids, $conflict_ids, $choice_ids] as $set) {
      foreach (array_keys($set) as $id) {
        $knownIds[$id] = TRUE;
      }
    }
    foreach ($chapterIds as $cid) {
      $knownIds[$cid] = TRUE;
    }

    $ctx = [
      'payload' => $payload,
      'objects' => $objects,
      'task_ids' => array_fill_keys(array_keys($taskById), TRUE),
      'task_by_id' => $taskById,
      'scene_ids' => $sceneIds,
      'chapter_ids' => array_fill_keys($chapterIds, TRUE),
      'explicit_chapters' => $explicit_chapters,
      'actor_ids' => $actor_ids,
      'item_ids' => $item_ids,
      'item_supply' => $item_supply,
      'room_ids' => $room_ids,
      'location_ids' => $location_ids,
      'institution_ids' => $institution_ids,
      'faction_ids' => $faction_ids,
      'known_ids' => $knownIds,
      'objective_by_id' => $objectiveById,
      'conflict_ids' => $conflict_ids,
      'choice_ids' => $choice_ids,
      'profile' => $profile,
    ];

    // Chapters.
    $seen_chapters = [];
    foreach ($chapter_source ?? [] as $idx => $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? $chapter['id'] ?? ''));
      if ($chapter_id !== '') {
        if (isset($seen_chapters[$chapter_id])) {
          $this->add($findings, $this->finding('chapter_duplicate_id', 'error', "chapters[$idx].chapter_id", "Chapter '$chapter_id' is defined more than once.", 'chapter', $chapter_id));
        }
        $seen_chapters[$chapter_id] = TRUE;
        $has_scene = FALSE;
        foreach ($scenes as $scene) {
          if (trim((string) ($scene['chapter_id'] ?? '')) === $chapter_id) {
            $has_scene = TRUE;
            break;
          }
        }
        if (!$has_scene) {
          $this->add($findings, $this->finding('chapter_without_scenes', 'error', "chapters[$idx]", "Chapter '$chapter_id' has no scenes.", 'chapter', $chapter_id));
        }
      }
    }
    $chapter_orders = [];
    foreach ($chapter_source ?? [] as $idx => $chapter) {
      if (!is_array($chapter) || !array_key_exists('order', $chapter)) {
        continue;
      }
      $order = $this->parseCount($chapter['order']);
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? $chapter['id'] ?? ''));
      if ($order === NULL || $order < 1) {
        $this->add($findings, $this->finding('chapter_order_invalid', 'error', "chapters[$idx].order", "Chapter order must be an integer >= 1.", 'chapter', $chapter_id));
      }
      elseif (isset($chapter_orders[$order])) {
        $this->add($findings, $this->finding('chapter_order_invalid', 'error', "chapters[$idx].order", "Chapter order $order is duplicated.", 'chapter', $chapter_id));
      }
      else {
        $chapter_orders[$order] = $chapter_id;
      }
    }

    // Scenes.
    $seen_scenes = [];
    $scene_entries_by_chapter = [];
    foreach ($scenes as $idx => $scene) {
      $scene_id = trim((string) ($scene['scene_id'] ?? ''));
      if ($scene_id === '' || isset($seen_scenes[$scene_id])) {
        $this->add($findings, $this->finding('scene_duplicate_id', 'error', "process_flow.journal_entries[$idx].scene_id", $scene_id === '' ? 'Scene is missing a scene_id.' : "Scene '$scene_id' is defined more than once.", 'scene', $scene_id));
      }
      if ($scene_id !== '') {
        $seen_scenes[$scene_id] = TRUE;
      }
      $chapter_id = trim((string) ($scene['chapter_id'] ?? ''));
      if ($explicit_chapters !== [] && ($chapter_id === '' || !isset($explicit_chapters[$chapter_id]))) {
        $this->add($findings, $this->finding('scene_chapter_unknown', 'error', "process_flow.journal_entries[$idx].chapter_id", "Scene '$scene_id' references unknown chapter '$chapter_id'.", 'scene', $scene_id));
      }
      $title = trim((string) ($scene['title'] ?? ''));
      $summary = trim((string) ($scene['summary'] ?? ''));
      if ($title === '' || $summary === '') {
        $this->add($findings, $this->finding('scene_name_missing', 'error', "process_flow.journal_entries[$idx]", "Scene '$scene_id' needs a title and summary.", 'scene', $scene_id));
      }
      $scene_entries_by_chapter[$chapter_id][] = ['idx' => $idx, 'scene_id' => $scene_id, 'order' => $scene['order'] ?? NULL];
      $this->validateSceneTrigger($scene, $idx, $scene_id, $ctx, $findings);
      if (isset($scene['foreshadows_scene_id']) && is_string($scene['foreshadows_scene_id']) && trim($scene['foreshadows_scene_id']) !== '') {
        $target = trim($scene['foreshadows_scene_id']);
        if (!isset($sceneIds[$target])) {
          $this->add($findings, $this->finding('orphan_reference', 'error', "process_flow.journal_entries[$idx].foreshadows_scene_id", "Scene '$scene_id' foreshadows unknown scene '$target'.", 'scene', $scene_id));
        }
      }
    }

    // Scene order and reachability.
    $chapter_ranks = $this->chapterRanks($explicit_chapters, $scenes, $tasks);
    $scene_ranks = [];
    foreach ($scene_entries_by_chapter as $chapter_id => $entries) {
      $seen_orders = [];
      $missing_orders = [];
      foreach ($entries as $entry) {
        if ($entry['order'] === NULL || $entry['order'] === '') {
          $missing_orders[] = $entry;
          continue;
        }
        $order = $this->parseCount($entry['order']);
        if ($order === NULL || $order < 1 || isset($seen_orders[$order])) {
          $this->add($findings, $this->finding('scene_order_invalid', 'error', "process_flow.journal_entries[{$entry['idx']}].order", "Scene '{$entry['scene_id']}' has an invalid or duplicate order.", 'scene', $entry['scene_id']));
          continue;
        }
        $seen_orders[$order] = $entry['scene_id'];
      }
      if (count($entries) > 1 || $missing_orders !== []) {
        foreach ($missing_orders as $entry) {
          if (count($entries) > 1) {
            $this->add($findings, $this->finding('scene_order_invalid', 'error', "process_flow.journal_entries[{$entry['idx']}].order", "Scene '{$entry['scene_id']}' is missing an order within chapter '$chapter_id'.", 'scene', $entry['scene_id']));
          }
        }
      }
      ksort($seen_orders);
      $position = 0;
      foreach ($entries as $entry) {
        $order = $entry['order'] !== NULL ? $this->parseCount($entry['order']) : NULL;
        $order_valid = $order !== NULL && $order > 0 && ($seen_orders[$order] ?? NULL) === $entry['scene_id'];
        $rank = $order_valid ? $order : (++$position);
        if ($entry['scene_id'] !== '') {
          $scene_ranks[$entry['scene_id']] = [
            'chapter_rank' => $chapter_ranks[$chapter_id] ?? (array_search($chapter_id, array_keys($scene_entries_by_chapter), TRUE) ?: 0) + 1,
            'order_rank' => $rank,
            'order_valid' => $order_valid,
          ];
        }
      }
    }

    $this->validateSceneReachability($scenes, $tasks, $scene_ranks, $ctx, $findings);

    foreach ($scenes as $idx => $scene) {
      if (isset($scene['foreshadows_scene_id'])) {
        // Foreshadow cycle check.
        $visited = [];
        $current_id = trim((string) ($scene['scene_id'] ?? ''));
        $by_id = [];
        foreach ($scenes as $s) {
          if (is_array($s) && trim((string) ($s['scene_id'] ?? '')) !== '') {
            $by_id[trim((string) $s['scene_id'])] = $s;
          }
        }
        $chain = [$current_id];
        $cursor = $current_id;
        $cycle = FALSE;
        while (isset($by_id[$cursor]['foreshadows_scene_id']) && is_string($by_id[$cursor]['foreshadows_scene_id']) && trim($by_id[$cursor]['foreshadows_scene_id']) !== '') {
          $next = trim($by_id[$cursor]['foreshadows_scene_id']);
          if ($next === $current_id || isset($visited[$next])) {
            $cycle = TRUE;
            break;
          }
          $visited[$next] = TRUE;
          $chain[] = $next;
          $cursor = $next;
        }
        if ($cycle) {
          $this->add($findings, $this->finding('scene_foreshadow_cycle', 'warning', "process_flow.journal_entries[$idx].foreshadows_scene_id", "Scene '$current_id' foreshadow chain forms a cycle.", 'scene', $current_id));
        }
      }
    }

    // Conflicts.
    foreach ((array) ($pf['conflicts'] ?? []) as $idx => $conflict) {
      if (!is_array($conflict)) {
        continue;
      }
      $conflict_id = trim((string) ($conflict['conflict_id'] ?? ''));
      foreach (['introduced_scene_id', 'resolved_scene_id'] as $key) {
        if (isset($conflict[$key]) && is_string($conflict[$key]) && trim($conflict[$key]) !== '' && !isset($sceneIds[trim($conflict[$key])])) {
          $this->add($findings, $this->finding('orphan_reference', 'error', "process_flow.conflicts[$idx].$key", "Conflict '$conflict_id' references unknown scene '" . trim($conflict[$key]) . "'.", 'conflict', $conflict_id));
        }
      }
      foreach (['escalation_scene_ids', 'resolved_scene_ids', 'open_thread_scene_ids'] as $key) {
        if (!isset($conflict[$key]) || !is_array($conflict[$key])) {
          continue;
        }
        foreach ($conflict[$key] as $sidx => $sid) {
          if (is_string($sid) && trim($sid) !== '' && !isset($sceneIds[trim($sid)])) {
            $this->add($findings, $this->finding('orphan_reference', 'error', "process_flow.conflicts[$idx].$key.$sidx", "Conflict '$conflict_id' references unknown scene '" . trim($sid) . "'.", 'conflict', $conflict_id));
          }
        }
      }
    }

    // Objectives.
    $objective_valid = [];
    $objective_missing = [];
    $objective_children = [];
    $seen_objective_ids = [];
    $seen_objective_entries = [];
    $top_level_ids = [];
    foreach ($objective_rows as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $top_level_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($top_level_id !== '') {
        $top_level_ids[$top_level_id] = TRUE;
      }
    }
    $objective_graph = [
      'top_ids' => $top_level_ids,
      'all_ids' => $top_level_ids,
      'inline_owner' => [],
      'children' => [],
    ];
    foreach ($objective_rows as $idx => $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '' || isset($seen_objective_ids[$objective_id])) {
        $this->add($findings, $this->finding('objective_duplicate_id', 'error', "process_flow.{$objectives_key}[$idx].objective_id", $objective_id === '' ? 'Objective is missing an objective_id.' : "Objective '$objective_id' is defined more than once.", 'objective', $objective_id));
      }
      if ($objective_id !== '') {
        $seen_objective_ids[$objective_id] = TRUE;
      }
      $result = $this->evaluateObjective($objective, "process_flow.{$objectives_key}[$idx]", $objective_id, $ctx, $findings, $objective_graph);
      if ($objective_id !== '') {
        $seen_objective_entries[$objective_id] = $objective;
        $objective_valid[$objective_id] = empty($result['missing']);
        $objective_missing[$objective_id] = $result['missing'];
        if ($result['children'] !== []) {
          $objective_children[$objective_id] = $result['children'];
        }
      }
    }

    // Composite child references and cycles.
    foreach ($objective_graph['children'] as $objective_id => $children) {
      $state = [];
      foreach ($children as $child_id) {
        if (!isset($objective_graph['all_ids'][$child_id])) {
          $this->add($findings, $this->finding('composite_children_invalid', 'error', "process_flow.$objectives_key.objective:$objective_id.children", "Composite objective '$objective_id' references unknown child '$child_id'.", 'objective', $objective_id));
          if (isset($objective_valid[$objective_id])) {
            $objective_valid[$objective_id] = FALSE;
            $objective_missing[$objective_id][] = 'composite_children_invalid';
          }
        }
      }
      $has_cycle = $this->detectChildrenCycle($objective_id, $objective_graph['children'], $state);
      if ($has_cycle) {
        $this->add($findings, $this->finding('composite_children_invalid', 'error', "process_flow.$objectives_key.objective:$objective_id.children", "Composite objective '$objective_id' has a cyclic child dependency.", 'objective', $objective_id));
        if (isset($objective_valid[$objective_id])) {
          $objective_valid[$objective_id] = FALSE;
          $objective_missing[$objective_id][] = 'composite_children_invalid';
        }
      }
    }

    // Objective ownership (orphans).
    $friendly_id = static function (string $value): string {
      $value = preg_replace('/^draft-[0-9a-f-]+-/i', '', $value) ?? $value;
      $value = preg_replace('/^storyline-/', '', $value) ?? $value;
      $value = str_replace(['-', '_'], ' ', $value);
      $value = trim((string) preg_replace('/\s+/', ' ', $value));
      return $value !== '' ? $value : 'unnamed';
    };
    $objective_label = static function (array $objective, string $objective_id) use ($friendly_id): string {
      $description = trim((string) ($objective['description'] ?? ''));
      return $description !== '' ? $description : $friendly_id($objective_id);
    };
    $task_label = static function (array $task, string $task_id) use ($friendly_id): string {
      $goal = trim((string) ($task['goal_text'] ?? ''));
      if ($goal === '' && is_array($task['goal'] ?? NULL)) {
        $goal = trim((string) (($task['goal']['text'] ?? $task['goal']['goal_text'] ?? '')));
      }
      return $goal !== '' ? $goal : $friendly_id($task_id);
    };
    foreach ($objective_rows as $idx => $objective) {
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $owner = trim((string) ($objective['task_id'] ?? ''));
      if ($owner === '' || !isset($taskById[$owner])) {
        $label = $objective_label(is_array($objective) ? $objective : [], $objective_id);
        $this->add($findings, $this->finding(
          'objective_orphan_task',
          'error',
          "process_flow.{$objectives_key}[$idx].task_id",
          sprintf('Objective "%s" is not linked to any known quest.', $label),
          'objective',
          $objective_id
        ));
        continue;
      }
      $task = $taskById[$owner];
      $approaches = is_array($task['approaches'] ?? NULL) ? $task['approaches'] : [];
      if ($approaches !== []) {
        $referenced = FALSE;
        foreach ($approaches as $approach) {
          if (!is_array($approach)) {
            continue;
          }
          $oids = is_string($approach['objective_ids'] ?? NULL)
            ? [$approach['objective_ids']]
            : (is_array($approach['objective_ids'] ?? NULL) ? $approach['objective_ids'] : []);
          foreach ($oids as $oid) {
            if (trim((string) $oid) === $objective_id) {
              $referenced = TRUE;
              break 2;
            }
          }
        }
        if (!$referenced) {
          $label = $objective_label(is_array($objective) ? $objective : [], $objective_id);
          $quest_label = $task_label($task, $owner);
          $this->add($findings, $this->finding(
            'objective_orphan_task',
            'error',
            "process_flow.{$objectives_key}[$idx].objective_id",
            sprintf('Objective "%s" is not referenced by any approach of quest "%s".', $label, $quest_label),
            'objective',
            $objective_id
          ));
        }
      }
    }

    // Branch choices.
    $seen_choices = [];
    foreach ($branchChoices as $idx => $choice) {
      $decision_id = trim((string) ($choice['decision_id'] ?? ''));
      $choice_id = trim((string) ($choice['choice_id'] ?? ''));
      $key = $decision_id . '|' . $choice_id;
      if ($choice_id === '' || isset($seen_choices[$key])) {
        $this->add($findings, $this->finding('branch_choice_duplicate_id', 'error', "process_flow.branch_choices[$idx]", $choice_id === '' ? 'Branch choice is missing a choice_id.' : "Branch choice '$choice_id' is duplicated for decision '$decision_id'.", 'choice', $choice_id));
      }
      $seen_choices[$key] = TRUE;
      if (isset($choice['trigger'])) {
        $trigger = $choice['trigger'];
        if (is_array($trigger)) {
          $type = trim((string) ($trigger['type'] ?? ''));
          if ($type === '' || !in_array($type, self::BRANCH_TRIGGER_TYPES, TRUE) || (isset($trigger['unparsed']) && $trigger['unparsed'])) {
            $this->add($findings, $this->finding('choice_trigger_unparsed', 'error', "process_flow.branch_choices[$idx].trigger", "Branch choice '$choice_id' has an unparseable trigger.", 'choice', $choice_id));
          }
        }
        elseif (is_string($trigger) && trim($trigger) !== '') {
          if (str_contains($trigger, '"unparsed"') || str_contains($trigger, 'unparsed')) {
            $this->add($findings, $this->finding('choice_trigger_unparsed', 'error', "process_flow.branch_choices[$idx].trigger", "Branch choice '$choice_id' has an unparseable trigger.", 'choice', $choice_id));
          }
        }
        else {
          $this->add($findings, $this->finding('choice_trigger_unparsed', 'error', "process_flow.branch_choices[$idx].trigger", "Branch choice '$choice_id' has an unparseable trigger.", 'choice', $choice_id));
        }
      }
      foreach (['target_task_id' => 'task', 'target_scene_id' => 'scene'] as $key => $type) {
        if (isset($choice[$key]) && is_string($choice[$key]) && trim($choice[$key]) !== '') {
          $target = trim($choice[$key]);
          $known = $type === 'task' ? isset($ctx['task_ids'][$target]) : isset($sceneIds[$target]);
          if (!$known) {
            $this->add($findings, $this->finding('choice_effect_target_unknown', 'error', "process_flow.branch_choices[$idx].$key", "Branch choice '$choice_id' targets unknown $type '$target'.", 'choice', $choice_id));
          }
        }
      }
      if (isset($choice['approach_id']) && is_string($choice['approach_id']) && trim($choice['approach_id']) !== '') {
        $source_task = trim((string) ($choice['source_task_id'] ?? ''));
        $approach_id = trim($choice['approach_id']);
        $found = FALSE;
        if ($source_task !== '' && isset($taskById[$source_task])) {
          foreach ((array) ($taskById[$source_task]['approaches'] ?? []) as $approach) {
            if (is_array($approach) && trim((string) ($approach['approach_id'] ?? '')) === $approach_id) {
              $found = TRUE;
              break;
            }
          }
        }
        if (!$found) {
          $this->add($findings, $this->finding('orphan_reference', 'error', "process_flow.branch_choices[$idx].approach_id", "Branch choice '$choice_id' references unknown approach '$approach_id'.", 'choice', $choice_id));
        }
      }
      $this->validateChoiceEffects($choice, $idx, $choice_id, $ctx, $findings);
    }

    // Tasks.
    $task_evaluations = [];
    $seen_task_ids = [];
    foreach ($tasks as $idx => $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id === '' || isset($seen_task_ids[$task_id])) {
        $this->add($findings, $this->finding('task_id_duplicate', 'error', "process_flow.tasks[$idx].task_id", $task_id === '' ? 'Task is missing a task_id.' : "Task '$task_id' is defined more than once.", 'task', $task_id));
      }
      if ($task_id !== '') {
        $seen_task_ids[$task_id] = TRUE;
      }
      if ($this->idIntegrity === NULL && $task_id !== '') {
        if (strlen($task_id) < 2 || strlen($task_id) > 96 || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $task_id)) {
          $this->add($findings, $this->finding('task_id_invalid', 'error', "process_flow.tasks[$idx].task_id", "Task id '$task_id' must be 2-96 lowercase alphanumeric characters separated by hyphens.", 'task', $task_id));
        }
        else {
          $reserved = $this->reservedWordList();
          if ($reserved !== [] && in_array(strtolower($task_id), $reserved, TRUE)) {
            $this->add($findings, $this->finding('task_id_reserved', 'error', "process_flow.tasks[$idx].task_id", "Task id '$task_id' is a reserved identifier.", 'task', $task_id));
          }
        }
      }

      $scene_id = trim((string) ($task['scene_id'] ?? ''));
      if ($scene_id === '' || !isset($sceneIds[$scene_id])) {
        $this->add($findings, $this->finding('task_scene_unknown', 'error', "process_flow.tasks[$idx].scene_id", "Task '$task_id' references unknown scene '$scene_id'.", 'task', $task_id));
      }
      $chapter_id = trim((string) ($task['chapter_id'] ?? ''));
      if ($explicit_chapters !== [] && ($chapter_id === '' || !isset($explicit_chapters[$chapter_id]))) {
        $this->add($findings, $this->finding('orphan_reference', 'error', "process_flow.tasks[$idx].chapter_id", "Task '$task_id' references unknown chapter '$chapter_id'.", 'task', $task_id));
      }

      $goal = trim((string) ($task['goal_text'] ?? ''));
      if (isset($task['goal']) && is_array($task['goal']) && isset($task['goal']['text'])) {
        $goal = trim((string) $task['goal']['text']);
      }
      $goal_ok = $goal !== '';
      if (!$goal_ok) {
        $this->add($findings, $this->finding('task_goal_missing', 'error', "process_flow.tasks[$idx].goal", "Task '$task_id' is missing a goal.", 'task', $task_id));
      }

      $assigned = [];
      foreach ($objective_rows as $objective) {
        if (trim((string) ($objective['task_id'] ?? '')) === $task_id) {
          $objective_id = trim((string) ($objective['objective_id'] ?? ''));
          if ($objective_id !== '') {
            $assigned[$objective_id] = TRUE;
          }
        }
      }

      $approaches = is_array($task['approaches'] ?? NULL) ? array_values(array_filter($task['approaches'], 'is_array')) : [];
      $missing = [];
      if (!$goal_ok) {
        $missing[] = 'task_goal_missing';
      }
      $approach_checks = [];
      $path_ok = FALSE;
      if ($approaches !== []) {
        $path_ok = TRUE;
        foreach ($approaches as $aidx => $approach) {
          $approach_id = trim((string) ($approach['approach_id'] ?? ''));
          $check = TRUE;
          $visibility = $approach['visibility'] ?? NULL;
          if (!is_string($visibility) || !in_array(trim($visibility), self::APPROACH_VISIBILITIES, TRUE)) {
            $this->add($findings, $this->finding('approach_visibility_invalid', 'error', "process_flow.tasks[$idx].approaches[$aidx].visibility", "Approach '$approach_id' has an invalid visibility.", 'approach', $approach_id));
          }
          $oids = is_string($approach['objective_ids'] ?? NULL)
            ? [$approach['objective_ids']]
            : (is_array($approach['objective_ids'] ?? NULL) ? $approach['objective_ids'] : []);
          $oids = array_values(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $oids), static fn(string $v): bool => $v !== ''));
          if ($oids === []) {
            $this->add($findings, $this->finding('approach_without_objectives', 'error', "process_flow.tasks[$idx].approaches[$aidx].objective_ids", "Approach '$approach_id' has no objectives.", 'approach', $approach_id));
            $missing[] = 'approach_without_objectives';
            $check = FALSE;
          }
          foreach ($oids as $oid) {
            if (!isset($objectiveById[$oid]) || trim((string) ($objectiveById[$oid]['task_id'] ?? '')) !== $task_id) {
              $this->add($findings, $this->finding('approach_objective_task_mismatch', 'error', "process_flow.tasks[$idx].approaches[$aidx].objective_ids", "Approach '$approach_id' references objective '$oid' that does not belong to task '$task_id'.", 'approach', $approach_id));
              $missing[] = 'approach_objective_task_mismatch';
              $check = FALSE;
            }
          }
          if (isset($approach['reveal_when'])) {
            $this->validateRevealWhen($approach['reveal_when'], "process_flow.tasks[$idx].approaches[$aidx].reveal_when", $approach_id, $ctx, $findings);
          }
          if (isset($approach['rewards']) && is_array($approach['rewards'])) {
            $this->validateRewards($task_id, $approach['rewards'], "process_flow.tasks[$idx].approaches[$aidx].rewards", $ctx, $findings);
          }
          $approach_checks[] = $check;
        }
      }
      else {
        if ($goal_ok && ($objectives_key !== 'objective_completion_criteria' || $assigned === [])) {
          $this->add($findings, $this->finding('task_goal_without_approach', 'error', "process_flow.tasks[$idx].approaches", "Task '$task_id' has a goal but no approach to complete it.", 'task', $task_id));
          $missing[] = 'task_goal_without_approach';
        }
        elseif ($assigned !== []) {
          $path_ok = TRUE;
        }
      }

      $objective_checks = [];
      foreach (array_keys($assigned) as $oid) {
        $valid = $objective_valid[$oid] ?? FALSE;
        $objective_checks[] = $valid;
        if (!$valid) {
          foreach (($objective_missing[$oid] ?? ['objective_contract_missing_field']) as $code) {
            $missing[] = $code;
          }
        }
      }

      $playable = $goal_ok && $path_ok && !in_array(FALSE, $approach_checks, TRUE) && !in_array(FALSE, $objective_checks, TRUE) && $assigned !== [];
      if (!$playable && $assigned === [] && !in_array('task_goal_without_approach', $missing, TRUE) && $approaches === []) {
        $missing[] = $goal_ok ? 'task_goal_without_approach' : 'task_goal_missing';
      }

      $checks = 0;
      $satisfied = 0;
      $checks++;
      $satisfied += $goal_ok ? 1 : 0;
      $checks++;
      $satisfied += $path_ok ? 1 : 0;
      foreach ($approach_checks as $ok) {
        $checks++;
        $satisfied += $ok ? 1 : 0;
      }
      foreach ($objective_checks as $ok) {
        $checks++;
        $satisfied += $ok ? 1 : 0;
      }
      $percent = 0;
      if ($playable) {
        $percent = 100;
      }
      elseif ($checks > 0) {
        $percent = (int) floor(($satisfied / $checks) * 100);
      }

      if ($task_id !== '' && !isset($task_evaluations[$task_id])) {
        $task_evaluations[$task_id] = [
          'playable' => $playable,
          'completion_percent' => max(0, min(100, $percent)),
          'missing' => array_values(array_unique($missing)),
        ];
      }

      // Task unlocks.
      foreach (['unlocks_after', 'unlocks_to'] as $key) {
        if (!array_key_exists($key, $task)) {
          continue;
        }
        $targets = is_string($task[$key]) ? [$task[$key]] : (is_array($task[$key]) ? $task[$key] : []);
        foreach ($targets as $target) {
          if (!is_scalar($target)) {
            continue;
          }
          $target_id = trim((string) $target);
          if ($target_id === '') {
            continue;
          }
          if (!isset($taskById[$target_id])) {
            $this->add($findings, $this->finding('task_unlock_target_unknown', 'error', "process_flow.tasks[$idx].$key", "Task '$task_id' references unknown $key task '$target_id'.", 'task', $task_id));
            continue;
          }
          if ($key === 'unlocks_to' && $scene_id !== '' && isset($scene_ranks[$scene_id])) {
            $target_scene = trim((string) ($taskById[$target_id]['scene_id'] ?? ''));
            if ($target_scene !== '' && isset($scene_ranks[$target_scene])) {
              if ($this->rankLess($scene_ranks[$target_scene], $scene_ranks[$scene_id])) {
                $this->add($findings, $this->finding('task_unlock_scene_order_conflict', 'warning', "process_flow.tasks[$idx].$key", "Task '$task_id' unlocks task '$target_id' in an earlier scene.", 'task', $task_id));
              }
            }
          }
        }
      }

      // Task metadata.
      $this->validateTaskMetadata($task, $idx, $task_id, $ctx, $findings);
    }

    if ($this->idIntegrity instanceof StorylineDraftIdIntegrityService) {
      try {
        foreach ($this->idIntegrity->findings($payload) as $integrity_finding) {
          if (!is_array($integrity_finding)) {
            continue;
          }
          $severity = (string) ($integrity_finding['severity'] ?? 'error');
          $code = (string) ($integrity_finding['code'] ?? 'draft_id_invalid');
          $entity_type = (string) ($integrity_finding['entity_type'] ?? 'storyline');
          $entity_id = (string) ($integrity_finding['entity_id'] ?? '');
          $message = (string) ($integrity_finding['message'] ?? $code);
          if (!empty($integrity_finding['suggestion']) && is_string($integrity_finding['suggestion'])) {
            $message .= ' ' . $integrity_finding['suggestion'];
          }
          $this->add($findings, $this->finding(
            $code,
            $severity,
            (string) ($integrity_finding['path'] ?? ''),
            $message,
            $entity_type,
            $entity_id
          ));
        }
      }
      catch (\Throwable) {
        // Identifier integrity unavailable in this context.
      }
    }

    // Deduplicate findings and drop anything without a valid severity.
    $deduped = [];
    $seen = [];
    foreach ($findings as $finding) {
      if (!is_array($finding) || !in_array($finding['severity'] ?? '', ['error', 'warning', 'info'], TRUE)) {
        continue;
      }
      $key = implode('|', [
        (string) ($finding['code'] ?? ''),
        (string) ($finding['severity'] ?? ''),
        (string) ($finding['path'] ?? ''),
        (string) ($finding['object_ref']['type'] ?? ''),
        (string) ($finding['object_ref']['id'] ?? ''),
        (string) ($finding['message'] ?? ''),
      ]);
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $deduped[] = $finding;
    }

    return $deduped;
  }

  private function chapterRanks(array $explicit_chapters, array $scenes, array $tasks): array {
    $ranks = [];
    foreach ($explicit_chapters as $chapter_id => $chapter) {
      if (is_array($chapter) && array_key_exists('order', $chapter)) {
        $order = $this->parseCount($chapter['order']);
        if ($order !== NULL && $order > 0) {
          $ranks[$chapter_id] = $order;
        }
      }
    }
    $position = 0;
    foreach ($scenes as $scene) {
      $cid = trim((string) ($scene['chapter_id'] ?? ''));
      if ($cid !== '' && !isset($ranks[$cid])) {
        $ranks[$cid] = max($ranks !== [] ? max($ranks) + 1 : 1, ++$position);
      }
    }
    foreach ($tasks as $task) {
      $cid = trim((string) ($task['chapter_id'] ?? ''));
      if ($cid !== '' && !isset($ranks[$cid])) {
        $ranks[$cid] = max($ranks !== [] ? max($ranks) + 1 : 1, ++$position);
      }
    }
    return $ranks;
  }

  private function rankLess(array $a, array $b): bool {
    if (($a['chapter_rank'] ?? 0) !== ($b['chapter_rank'] ?? 0)) {
      return ($a['chapter_rank'] ?? 0) < ($b['chapter_rank'] ?? 0);
    }
    return ($a['order_rank'] ?? 0) < ($b['order_rank'] ?? 0);
  }

  private function validateSceneReachability(array $scenes, array $tasks, array $scene_ranks, array $ctx, array &$findings): void {
    if (count($scenes) <= 1) {
      return;
    }
    $sceneIds = [];
    foreach ($scenes as $scene) {
      $sid = trim((string) ($scene['scene_id'] ?? ''));
      if ($sid !== '') {
        $sceneIds[$sid] = $scene;
      }
    }
    if ($sceneIds === []) {
      return;
    }
    // Entry scene: first scene in the earliest chapter/order.
    $entry = NULL;
    $best = NULL;
    foreach ($sceneIds as $sid => $scene) {
      $rank = $scene_ranks[$sid] ?? ['chapter_rank' => PHP_INT_MAX, 'order_rank' => PHP_INT_MAX];
      if ($best === NULL || $this->rankLess($rank, $best)) {
        $best = $rank;
        $entry = $sid;
      }
    }
    if ($entry === NULL) {
      return;
    }
    $reachable = [$entry => TRUE];
    // Sequential edges within chapters plus chapter chaining.
    $by_chapter = [];
    foreach ($sceneIds as $sid => $scene) {
      $by_chapter[trim((string) ($scene['chapter_id'] ?? ''))][$sid] = $scene_ranks[$sid] ?? ['chapter_rank' => 0, 'order_rank' => PHP_INT_MAX];
    }
    foreach ($by_chapter as $chapter_id => $entries) {
      uasort($entries, fn($x, $y) => $x['order_rank'] <=> $y['order_rank']);
      $previous = NULL;
      foreach (array_keys($entries) as $sid) {
        if ($previous !== NULL && ($entries[$sid]['order_valid'] ?? TRUE)) {
          $reachable[$sid] = TRUE;
        }
        $previous = $sid;
      }
    }
    $chapter_list = array_keys($by_chapter);
    usort($chapter_list, static function (string $a, string $b) use ($by_chapter): int {
      $ra = reset($by_chapter[$a]);
      $rb = reset($by_chapter[$b]);
      return ($ra['chapter_rank'] ?? 0) <=> ($rb['chapter_rank'] ?? 0) ?: strcmp($a, $b);
    });
    for ($i = 1, $count = count($chapter_list); $i < $count; $i++) {
      $first = NULL;
      foreach ($by_chapter[$chapter_list[$i]] as $sid => $rank) {
        if ($rank['order_valid'] ?? TRUE) {
          $first = $sid;
          break;
        }
      }
      if ($first !== NULL) {
        $reachable[$first] = TRUE;
      }
    }
    // Unlock edges: a task in a reached scene unlocks targets in target scenes.
    $changed = TRUE;
    $guard = 0;
    while ($changed && $guard++ < 50) {
      $changed = FALSE;
      foreach ($tasks as $task) {
        $task_scene = trim((string) ($task['scene_id'] ?? ''));
        if ($task_scene === '' || !isset($reachable[$task_scene])) {
          continue;
        }
        foreach ((array) ($task['unlocks_to'] ?? []) as $target_task_id) {
          if (!is_string($target_task_id)) {
            continue;
          }
          $target_task = $ctx['task_by_id'][trim($target_task_id)] ?? NULL;
          if (!is_array($target_task)) {
            continue;
          }
          $target_scene = trim((string) ($target_task['scene_id'] ?? ''));
          if ($target_scene !== '' && isset($sceneIds[$target_scene]) && !isset($reachable[$target_scene])) {
            $reachable[$target_scene] = TRUE;
            $changed = TRUE;
          }
        }
      }
    }
    $severity = in_array($ctx['profile'], ['publish', 'publication', 'stage2'], TRUE) ? 'error' : 'warning';
    foreach ($sceneIds as $sid => $scene) {
      if (!isset($reachable[$sid])) {
        $this->add($findings, $this->finding('scene_unreachable', $severity, "process_flow.journal_entries.scene:$sid", "Scene '$sid' has no progression path from the storyline entry.", 'scene', $sid));
      }
    }
  }

  private function validateSceneTrigger(array $scene, int $idx, string $scene_id, array $ctx, array &$findings): void {
    if (!array_key_exists('trigger', $scene) || $scene['trigger'] === NULL || $scene['trigger'] === '') {
      return;
    }
    $trigger = $scene['trigger'];
    if (is_string($trigger)) {
      if (trim($trigger) === '' || str_contains($trigger, 'unparsed')) {
        $this->add($findings, $this->finding('scene_trigger_invalid', 'error', "process_flow.journal_entries[$idx].trigger", "Scene '$scene_id' has an invalid trigger.", 'scene', $scene_id));
      }
      return;
    }
    if (!is_array($trigger)) {
      $this->add($findings, $this->finding('scene_trigger_invalid', 'error', "process_flow.journal_entries[$idx].trigger", "Scene '$scene_id' has an invalid trigger.", 'scene', $scene_id));
      return;
    }
    $type = trim((string) ($trigger['type'] ?? ''));
    if ($type === '' || !in_array($type, $this->sceneTriggerTypeList(), TRUE) || (isset($trigger['unparsed']) && $trigger['unparsed'])) {
      $this->add($findings, $this->finding('scene_trigger_invalid', 'error', "process_flow.journal_entries[$idx].trigger.type", "Scene '$scene_id' trigger type '$type' is not recognized.", 'scene', $scene_id));
      return;
    }
    $ref_id = trim((string) ($trigger['ref_id'] ?? ''));
    if (in_array($type, ['task_completed', 'room_entered', 'player_choice'], TRUE) && $ref_id === '') {
      $this->add($findings, $this->finding('scene_trigger_invalid', 'error', "process_flow.journal_entries[$idx].trigger.ref_id", "Scene '$scene_id' trigger '$type' requires a ref_id.", 'scene', $scene_id));
    }
    if ($type === 'timer' && trim((string) ($trigger['condition'] ?? '')) === '') {
      $this->add($findings, $this->finding('scene_trigger_invalid', 'error', "process_flow.journal_entries[$idx].trigger.condition", "Scene '$scene_id' timer trigger requires a condition.", 'scene', $scene_id));
    }
    if ($ref_id !== '') {
      $resolves = match ($type) {
        'task_completed', 'player_choice' => isset($ctx['task_ids'][$ref_id]) || isset($ctx['scene_ids'][$ref_id]) || isset($ctx['choice_ids'][$ref_id]),
        'room_entered' => isset($ctx['room_ids'][$ref_id]) || isset($ctx['scene_ids'][$ref_id]),
        default => isset($ctx['known_ids'][$ref_id]),
      };
      if (!$resolves) {
        $this->add($findings, $this->finding('scene_trigger_ref_unknown', 'error', "process_flow.journal_entries[$idx].trigger.ref_id", "Scene '$scene_id' trigger references unknown '$ref_id'.", 'scene', $scene_id));
      }
    }
  }

  private function validateRevealWhen(mixed $reveal_when, string $path, string $approach_id, array $ctx, array &$findings): void {
    if (!is_array($reveal_when)) {
      $this->add($findings, $this->finding('approach_reveal_target_unknown', 'error', $path, "Approach '$approach_id' has an invalid reveal condition.", 'approach', $approach_id));
      return;
    }
    if (isset($reveal_when['objective_id'])) {
      $oid = trim((string) $reveal_when['objective_id']);
      if ($oid === '' || !isset($ctx['objective_by_id'][$oid])) {
        $this->add($findings, $this->finding('approach_reveal_target_unknown', 'error', "$path.objective_id", "Approach '$approach_id' reveals on unknown objective '$oid'.", 'approach', $approach_id));
      }
      return;
    }
    if (isset($reveal_when['touchpoint']) && is_array($reveal_when['touchpoint'])) {
      $user_type = trim((string) ($reveal_when['touchpoint']['objective_type'] ?? ''));
      $ref = trim((string) ($reveal_when['touchpoint']['ref'] ?? ''));
      [$definitions, $aliases] = $this->objectiveRegistry();
      $canonical = $aliases[strtolower($user_type)] ?? strtolower($user_type);
      if ($user_type === '' || !isset($definitions[$canonical]) || $ref === '' || !isset($ctx['known_ids'][$ref])) {
        $this->add($findings, $this->finding('approach_reveal_target_unknown', 'error', "$path.touchpoint", "Approach '$approach_id' reveal touchpoint does not resolve.", 'approach', $approach_id));
      }
      return;
    }
    if (isset($reveal_when['scenes']) || isset($reveal_when['scene_id']) || isset($reveal_when['tasks']) || isset($reveal_when['task_id'])) {
      return;
    }
    $this->add($findings, $this->finding('approach_reveal_target_unknown', 'error', $path, "Approach '$approach_id' has an unresolved reveal condition.", 'approach', $approach_id));
  }

  /**
   * Evaluate a single objective row.
   */
  private function evaluateObjective(array $objective, string $path, string $objective_id, array $ctx, array &$findings, array &$objective_graph = []): array {
    $missing = [];
    $children_ids = [];
    if (!isset($objective_graph['top_ids'])) {
      $objective_graph = ['top_ids' => [], 'all_ids' => [], 'inline_owner' => [], 'children' => []];
    }
    [$definitions, $aliases] = $this->objectiveRegistry();

    $type_raw = strtolower(trim((string) ($objective['type'] ?? '')));
    $canonical = $aliases[$type_raw] ?? $type_raw;
    $definition = $definitions[$canonical] ?? NULL;
    if ($type_raw === '' || $definition === NULL) {
      $this->add($findings, $this->finding('objective_type_invalid', 'error', "$path.type", "Objective '$objective_id' has invalid type '$type_raw'.", 'objective', $objective_id));
      $missing[] = 'objective_type_invalid';
      return ['missing' => $missing, 'children' => []];
    }

    $required = [];
    if (is_array($definition['object_contract']['required_fields'] ?? NULL)) {
      $required = $definition['object_contract']['required_fields'];
    }
    elseif (is_array($definition['required_fields'] ?? NULL)) {
      $required = $definition['required_fields'];
    }
    foreach ($required as $field) {
      $value = $objective[$field] ?? NULL;
      if ($field === 'objective_id') {
        if ($objective_id === '') {
          $this->add($findings, $this->finding('objective_contract_missing_field', 'error', "$path.objective_id", "Objective is missing required field '$field'.", 'objective', $objective_id));
          $missing[] = 'objective_contract_missing_field';
        }
        continue;
      }
      if ($field === 'description') {
        if (!is_string($value) || trim($value) === '') {
          $this->add($findings, $this->finding('objective_contract_missing_field', 'error', "$path.description", "Objective '$objective_id' is missing required field 'description'.", 'objective', $objective_id));
          $missing[] = 'objective_contract_missing_field';
        }
        continue;
      }
      if ($value === NULL || $value === '' || (is_array($value) && $value === [])) {
        if (in_array($field, ['location', 'destination'], TRUE)) {
          $fallback = $objective['location_id'] ?? NULL;
          if (is_string($fallback) && trim($fallback) !== '') {
            continue;
          }
        }
        $this->add($findings, $this->finding('objective_contract_missing_field', 'error', "$path.$field", "Objective '$objective_id' is missing required field '$field'.", 'objective', $objective_id));
        $missing[] = 'objective_contract_missing_field';
      }
    }

    // Count validation for countable objective types.
    $status_check = is_array($definition['status_check'] ?? NULL) ? $definition['status_check'] : [];
    $countable = (($status_check['mode'] ?? '') === 'count') || in_array($canonical, ['collect', 'kill', 'investigate'], TRUE);
    if ($countable && array_key_exists('required', $objective)) {
      $parsed = $this->parseCount($objective['required']);
      if ($parsed === NULL || $parsed < 1) {
        $this->add($findings, $this->finding('objective_count_invalid', 'error', "$path.required", "Objective '$objective_id' requires a positive integer count.", 'objective', $objective_id));
        $missing[] = 'objective_count_invalid';
      }
    }

    // Target resolution.
    if (in_array($canonical, ['collect', 'gather', 'acquire', 'retrieve', 'deliver', 'item'], TRUE) || in_array('item', $required, TRUE)) {
      if (in_array($canonical, ['collect'], TRUE) || in_array('item', $required, TRUE)) {
        $item_id = trim((string) ($objective['item'] ?? ''));
        if ($item_id !== '') {
          if (!isset($ctx['item_ids'][$item_id])) {
            $this->add($findings, $this->finding(
              'objective_item_spec_missing',
              'error',
              "$path.item",
              "Objective '$objective_id' requires an item specification for '$item_id'.",
              'objective',
              $objective_id,
              [['label' => "Create item spec for $item_id", 'action' => 'create_item_spec', 'payload' => ['item_id' => $item_id]]]
            ));
            $missing[] = 'objective_item_spec_missing';
          }
          else {
            $demand = $this->parseCount($objective['required'] ?? 1) ?? 1;
            $supply = $ctx['item_supply'][$item_id] ?? NULL;
            if ($supply === NULL) {
              $this->add($findings, $this->finding('objective_item_quantity_unspecified', 'warning', "$path.item", "Objective '$objective_id' item '$item_id' has no declared supply quantity.", 'objective', $objective_id));
            }
            elseif ($supply < $demand) {
              $this->add($findings, $this->finding('objective_item_quantity_insufficient', 'error', "$path.item", "Objective '$objective_id' requires $demand of '$item_id' but only $supply is available.", 'objective', $objective_id));
              $missing[] = 'objective_item_quantity_insufficient';
            }
          }
        }
        if ($canonical === 'collect') {
          $expected = $this->collectSeriesExpectedCount($objective);
          if ($expected !== NULL && $expected > 1) {
            $series_count = $this->collectSeriesCountForBaseItem($item_id, $ctx['objective_by_id'] ?? []);
            if ($series_count > 0 && $series_count < $expected) {
              $this->add($findings, $this->finding(
                'objective_collect_series_incomplete',
                'error',
                "$path.item",
                "Objective '$objective_id' says to collect $expected '$item_id' item(s), but only $series_count numbered collect objective(s) reference '$item_id-*'.",
                'objective',
                $objective_id
              ));
              $missing[] = 'objective_collect_series_incomplete';
            }
          }
        }
      }
    }

    if (in_array($canonical, ['kill', 'interact', 'investigate'], TRUE)) {
      $target = trim((string) ($objective['target'] ?? ''));
      if ($target !== '') {
        $known = isset($ctx['actor_ids'][$target]) || isset($ctx['known_ids'][$target]);
        if (!$known) {
          $action_type = $canonical === 'kill' ? 'actor' : 'actor';
          $this->add($findings, $this->finding(
            'objective_actor_spec_missing',
            'error',
            "$path.target",
            "Objective '$objective_id' target '$target' is not defined.",
            'objective',
            $objective_id,
            [['label' => "Create $action_type spec for $target", 'action' => 'create_actor_spec', 'payload' => ['actor_id' => $target]]]
          ));
          $missing[] = 'objective_actor_spec_missing';
        }
      }
    }

    if (in_array($canonical, ['explore', 'escort'], TRUE)) {
      $location = '';
      foreach (['location', 'destination', 'location_id', 'destination_id'] as $location_field) {
        $location = trim((string) ($objective[$location_field] ?? ''));
        if ($location !== '') {
          break;
        }
      }
      if ($location !== '') {
        $known = isset($ctx['location_ids'][$location]) || isset($ctx['room_ids'][$location]) || isset($ctx['known_ids'][$location]);
        if (!$known) {
          $this->add($findings, $this->finding(
            'objective_location_spec_missing',
            'error',
            $canonical === 'escort' ? "$path.destination" : "$path.location",
            "Objective '$objective_id' location '$location' is not defined.",
            'objective',
            $objective_id,
            [['label' => "Create location spec for $location", 'action' => 'create_location_spec', 'payload' => ['location_id' => $location]]]
          ));
          $missing[] = 'objective_location_spec_missing';
        }
      }
    }

    if ($canonical === 'composite') {
      $children = $objective['children'] ?? NULL;
      $composite_path = preg_replace('/\[\d+\]$/', '', $path) . ".objective:$objective_id.children";
      if (!is_array($children) || $children === []) {
        $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' must have at least one child objective.", 'objective', $objective_id));
        $missing[] = 'composite_children_invalid';
      }
      else {
        $local_child_ids = [];
        $malformed = FALSE;
        foreach ($children as $child_index => $child) {
          $child_id = is_string($child) ? trim($child) : (is_array($child) ? trim((string) ($child['objective_id'] ?? '')) : '');
          if (!is_string($child) && !is_array($child)) {
            $malformed = TRUE;
          }
          if (is_array($child) && $child_id === '') {
            $malformed = TRUE;
          }
          if ($child_id !== '') {
            $children_ids[] = $child_id;
            $objective_graph['all_ids'][$child_id] = TRUE;
            if (isset($local_child_ids[$child_id])) {
              $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' has duplicate child '$child_id'.", 'objective', $objective_id));
              $missing[] = 'composite_children_invalid';
            }
            else {
              $local_child_ids[$child_id] = TRUE;
              if ($child_id !== $objective_id && isset($objective_graph['top_ids'][$child_id])) {
                $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' references child '$child_id', which is also a top-level objective.", 'objective', $objective_id));
                $missing[] = 'composite_children_invalid';
              }
              elseif (isset($objective_graph['inline_owner'][$child_id]) && $objective_graph['inline_owner'][$child_id] !== $objective_id) {
                $existing_owner = $objective_graph['inline_owner'][$child_id];
                $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' references child '$child_id', which is already owned by composite objective '$existing_owner'.", 'objective', $objective_id));
                $missing[] = 'composite_children_invalid';
              }
            }
          }
          if (is_array($child)) {
            if ($child_id !== '' && !isset($objective_graph['inline_owner'][$child_id])) {
              $objective_graph['inline_owner'][$child_id] = $objective_id;
            }
            $child_result = $this->evaluateObjective($child, "{$path}.children[{$child_index}]", $child_id, $ctx, $findings, $objective_graph);
            $missing = array_merge($missing, $child_result['missing']);
          }
        }
        if ($malformed) {
          $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' children are malformed.", 'objective', $objective_id));
          $missing[] = 'composite_children_invalid';
        }
        elseif ($children_ids === []) {
          $this->add($findings, $this->finding('composite_children_invalid', 'error', $composite_path, "Composite objective '$objective_id' children are malformed.", 'objective', $objective_id));
          $missing[] = 'composite_children_invalid';
        }
      }
      if ($objective_id !== '' && $children_ids !== []) {
        $objective_graph['children'][$objective_id] = array_values(array_unique($children_ids));
      }
    }

    return ['missing' => array_values(array_unique($missing)), 'children' => $children_ids];
  }

  private function detectChildrenCycle(string $objective_id, array $children_map, array &$state, array $stack = []): bool {
    if (!isset($children_map[$objective_id])) {
      return FALSE;
    }
    if (($state[$objective_id] ?? 0) === 1) {
      return TRUE;
    }
    if (($state[$objective_id] ?? 0) === 2) {
      return FALSE;
    }
    $state[$objective_id] = 1;
    foreach ($children_map[$objective_id] as $child_id) {
      if (isset($children_map[$child_id]) && $this->detectChildrenCycle($child_id, $children_map, $state, $stack)) {
        $state[$objective_id] = 2;
        return TRUE;
      }
    }
    $state[$objective_id] = 2;
    return FALSE;
  }

  private function validateChoiceEffects(array $choice, int $idx, string $choice_id, array $ctx, array &$findings): void {
    $effects = $choice['effects'] ?? NULL;
    if (!is_array($effects)) {
      return;
    }
    foreach ((array) ($effects['actors'] ?? []) as $aidx => $row) {
      if (!is_array($row)) {
        continue;
      }
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      if ($actor_id !== '' && !isset($ctx['actor_ids'][$actor_id]) && !isset($ctx['known_ids'][$actor_id])) {
        $this->add($findings, $this->finding('choice_effect_target_unknown', 'error', "process_flow.branch_choices[$idx].effects.actors[$aidx].actor_id", "Branch choice '$choice_id' references unknown actor '$actor_id'.", 'choice', $choice_id));
      }
    }
    foreach ((array) ($effects['environment'] ?? []) as $eidx => $row) {
      if (!is_array($row)) {
        continue;
      }
      $target_type = strtolower(trim((string) ($row['target_type'] ?? '')));
      $target_id = trim((string) ($row['target_id'] ?? ''));
      if ($target_id === '') {
        continue;
      }
      $known = TRUE;
      if ($target_type === 'room') {
        $known = isset($ctx['room_ids'][$target_id]) || isset($ctx['scene_ids'][$target_id]);
      }
      elseif (in_array($target_type, ['district', 'location'], TRUE)) {
        $known = isset($ctx['location_ids'][$target_id]) || isset($ctx['known_ids'][$target_id]) || $ctx['location_ids'] === [];
      }
      elseif ($target_type === 'world') {
        $known = TRUE;
      }
      if (!$known) {
        $this->add($findings, $this->finding('choice_effect_target_unknown', 'error', "process_flow.branch_choices[$idx].effects.environment[$eidx].target_id", "Branch choice '$choice_id' references unknown $target_type '$target_id'.", 'choice', $choice_id));
      }
    }
    foreach ((array) ($effects['storyline'] ?? []) as $sidx => $row) {
      if (!is_array($row)) {
        continue;
      }
      $target_type = strtolower(trim((string) ($row['target_type'] ?? '')));
      $target_id = trim((string) ($row['target_id'] ?? ''));
      if ($target_id === '') {
        continue;
      }
      $known = match ($target_type) {
        'task' => isset($ctx['task_ids'][$target_id]),
        'scene' => isset($ctx['scene_ids'][$target_id]),
        'conflict' => isset($ctx['conflict_ids'][$target_id]),
        'chapter' => isset($ctx['chapter_ids'][$target_id]),
        'storyline' => TRUE,
        default => isset($ctx['known_ids'][$target_id]),
      };
      if (!$known) {
        $this->add($findings, $this->finding('choice_effect_target_unknown', 'error', "process_flow.branch_choices[$idx].effects.storyline[$sidx].target_id", "Branch choice '$choice_id' references unknown $target_type '$target_id'.", 'choice', $choice_id));
      }
    }
  }

  private function validateTaskMetadata(array $task, int $idx, string $task_id, array $ctx, array &$findings): void {
    $pf = is_array($ctx['payload']['process_flow'] ?? NULL) ? $ctx['payload']['process_flow'] : [];
    $base_path = "process_flow.tasks[$idx]";
    $raw_defaults = $pf['quest_defaults'] ?? [];
    $raw_metadata = $task['quest_metadata'] ?? [];
    $defaults = is_array($raw_defaults) ? $raw_defaults : [];
    $metadata = is_array($raw_metadata) ? $raw_metadata : [];

    if ($raw_defaults !== [] && !is_array($raw_defaults)) {
      $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_defaults', "Task '$task_id' has invalid quest_defaults.", 'task', $task_id));
    }
    if ($raw_metadata !== [] && !is_array($raw_metadata)) {
      $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$base_path.quest_metadata", "Task '$task_id' has invalid quest_metadata.", 'task', $task_id));
    }

    if ($defaults === [] && $metadata === []) {
      $this->add($findings, $this->finding(
        'quest_metadata_default_used',
        'error',
        'process_flow.tasks.quest_metadata',
        "Task '$task_id' needs quest metadata. Set a quest type, level range, duration, and rewards/prerequisites/story impact where applicable; use a storyline quest_defaults block or task.quest_metadata.",
        'task',
        $task_id
      ));
      return;
    }

    foreach (array_keys($defaults) as $key) {
      if (!in_array($key, self::QUEST_DEFAULTS_KEYS, TRUE)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "quest_defaults.$key", "Task '$task_id' has invalid quest_defaults key '$key'.", 'task', $task_id));
      }
    }
    foreach (array_keys($metadata) as $key) {
      if (!in_array($key, self::QUEST_METADATA_KEYS, TRUE)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "quest_metadata.$key", "Task '$task_id' has invalid quest_metadata key '$key'.", 'task', $task_id));
      }
    }

    $combined = [];
    foreach (['quest_type', 'level_min', 'level_max', 'estimated_duration_minutes'] as $simple_key) {
      foreach ([['quest_defaults', $defaults], ['quest_metadata', $metadata]] as [$context, $values]) {
        if (!array_key_exists($simple_key, $values)) {
          continue;
        }
        $value = $values[$simple_key];
        if ($simple_key === 'quest_type') {
          if (!is_string($value) || !in_array(trim($value), self::ALLOWED_QUEST_TYPES, TRUE)) {
            $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$simple_key", "Task '$task_id' has invalid quest_type.", 'task', $task_id));
          }
          else {
            $combined['quest_type'] = trim($value);
          }
        }
        elseif (in_array($simple_key, ['level_min', 'level_max'], TRUE)) {
          if (!is_int($value) || $value < 1 || $value > 20) {
            $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$simple_key", "Task '$task_id' has invalid $simple_key.", 'task', $task_id));
          }
          else {
            $combined[$simple_key] = $value;
          }
        }
        else {
          if (!is_int($value) || $value < 1) {
            $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$simple_key", "Task '$task_id' has invalid estimated_duration_minutes.", 'task', $task_id));
          }
        }
      }
    }
    if (isset($combined['level_min'], $combined['level_max']) && $combined['level_min'] > $combined['level_max']) {
      $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.level_min', "Task '$task_id' level_min exceeds level_max.", 'task', $task_id));
    }

    foreach ([['quest_defaults', $defaults], ['quest_metadata', $metadata]] as [$context, $values]) {
      if (array_key_exists('rewards', $values)) {
        if (!is_array($values['rewards'])) {
          $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.rewards", "Task '$task_id' has invalid rewards.", 'task', $task_id));
        }
        else {
          $this->validateRewards($task_id, $values['rewards'], "$context.rewards", $ctx, $findings);
        }
      }
      if (array_key_exists('story_impact', $values)) {
        if (!is_array($values['story_impact'])) {
          $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.story_impact", "Task '$task_id' has invalid story_impact.", 'task', $task_id));
        }
        else {
          $this->validateStoryImpact($task_id, $values['story_impact'], "$context.story_impact", $ctx, $findings);
        }
      }
    }

    if (array_key_exists('tags', $metadata)) {
      $tags = $metadata['tags'];
      $valid = is_array($tags) && array_is_list($tags);
      if ($valid) {
        foreach ($tags as $tag) {
          if (!is_string($tag) || trim($tag) === '') {
            $valid = FALSE;
            break;
          }
        }
      }
      if (!$valid) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.tags', "Task '$task_id' has invalid tags.", 'task', $task_id));
      }
    }
    if (array_key_exists('gm_notes', $metadata) && !is_string($metadata['gm_notes'])) {
      $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.gm_notes', "Task '$task_id' has invalid gm_notes.", 'task', $task_id));
    }
    if (array_key_exists('prerequisites', $metadata)) {
      if (!is_array($metadata['prerequisites'])) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites', "Task '$task_id' has invalid prerequisites.", 'task', $task_id));
      }
      else {
        $this->validatePrerequisites($task_id, $metadata['prerequisites'], $ctx, $findings);
      }
    }
  }

  private function validatePrerequisites(string $task_id, array $prerequisites, array $ctx, array &$findings): void {
    foreach (array_keys($prerequisites) as $key) {
      if (!in_array($key, self::PREREQUISITE_KEYS, TRUE)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "quest_metadata.prerequisites.$key", "Task '$task_id' has invalid prerequisites key '$key'.", 'task', $task_id));
      }
    }
    $levels = [];
    foreach (['level_min', 'level_max'] as $level_key) {
      if (!array_key_exists($level_key, $prerequisites)) {
        continue;
      }
      $value = $prerequisites[$level_key];
      if (!is_int($value) || $value < 1 || $value > 20) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "quest_metadata.prerequisites.$level_key", "Task '$task_id' has invalid prerequisites.$level_key.", 'task', $task_id));
      }
      else {
        $levels[$level_key] = $value;
      }
    }
    if (isset($levels['level_min'], $levels['level_max']) && $levels['level_min'] > $levels['level_max']) {
      $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites.level_min', "Task '$task_id' prerequisite level_min exceeds level_max.", 'task', $task_id));
    }
    if (array_key_exists('completed_quests', $prerequisites)) {
      $completed = $prerequisites['completed_quests'];
      if (!is_array($completed) || !array_is_list($completed)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites.completed_quests', "Task '$task_id' has invalid completed_quests.", 'task', $task_id));
      }
      else {
        foreach ($completed as $id) {
          if (!is_string($id) || trim($id) === '') {
            $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites.completed_quests', "Task '$task_id' has invalid completed_quests.", 'task', $task_id));
            break;
          }
        }
      }
    }
    if (array_key_exists('reputation', $prerequisites)) {
      $rows = $prerequisites['reputation'];
      $valid = is_array($rows) && array_is_list($rows);
      if ($valid) {
        foreach ($rows as $row) {
          if (!is_array($row) || array_key_exists('institution', $row) === FALSE || array_key_exists('minimum', $row) === FALSE || array_diff(array_keys($row), ['institution', 'minimum']) !== [] || !is_string($row['institution']) || trim($row['institution']) === '' || !is_int($row['minimum'])) {
            $valid = FALSE;
            break;
          }
        }
      }
      if (!$valid) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites.reputation', "Task '$task_id' has invalid prerequisites.reputation.", 'task', $task_id));
      }
    }
    if (array_key_exists('items', $prerequisites)) {
      $rows = $prerequisites['items'];
      $valid = is_array($rows) && array_is_list($rows);
      if ($valid) {
        foreach ($rows as $row) {
          if (!is_array($row) || array_key_exists('item_id', $row) === FALSE || array_key_exists('quantity', $row) === FALSE || array_diff(array_keys($row), ['item_id', 'quantity']) !== [] || !is_string($row['item_id']) || trim($row['item_id']) === '' || !is_int($row['quantity']) || $row['quantity'] < 1) {
            $valid = FALSE;
            break;
          }
          $item_id = trim($row['item_id']);
          if (!isset($ctx['item_ids'][$item_id])) {
            $this->add($findings, $this->finding('prerequisite_item_unknown', 'error', 'quest_metadata.prerequisites.items', "Task '$task_id' prerequisite references unknown item '$item_id'.", 'task', $task_id));
            $valid = TRUE;
          }
        }
      }
      if (!$valid) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', 'quest_metadata.prerequisites.items', "Task '$task_id' has invalid prerequisites.items.", 'task', $task_id));
      }
    }
  }

  private function validateRewards(string $task_id, array $rewards, string $context, array $ctx, array &$findings): void {
    foreach (array_keys($rewards) as $key) {
      if (!in_array($key, self::REWARD_KEYS, TRUE)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$key", "Task '$task_id' has invalid rewards key '$key'.", 'task', $task_id));
      }
    }
    foreach (['xp', 'gold'] as $key) {
      if (array_key_exists($key, $rewards) && (!is_int($rewards[$key]) || $rewards[$key] < 0)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$key", "Task '$task_id' has invalid rewards.$key.", 'task', $task_id));
      }
    }
    if (array_key_exists('items', $rewards)) {
      $rows = $rewards['items'];
      $valid = is_array($rows) && array_is_list($rows);
      if ($valid) {
        foreach ($rows as $row) {
          if (!is_array($row) || array_key_exists('item_id', $row) === FALSE || array_diff(array_keys($row), ['item_id', 'quantity']) !== [] || !is_string($row['item_id']) || trim($row['item_id']) === '' || (array_key_exists('quantity', $row) && (!is_int($row['quantity']) || $row['quantity'] < 1))) {
            $valid = FALSE;
            break;
          }
          $item_id = trim($row['item_id']);
          if (!isset($ctx['item_ids'][$item_id])) {
            $this->add($findings, $this->finding(
              'reward_item_spec_missing',
              'error',
              "$context.items",
              "Task '$task_id' reward references item '$item_id' without a generation spec.",
              'task',
              $task_id,
              [['label' => "Create item spec for $item_id", 'action' => 'create_item_spec', 'payload' => ['item_id' => $item_id]]]
            ));
          }
        }
      }
      if (!$valid) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.items", "Task '$task_id' has invalid rewards.items.", 'task', $task_id));
      }
    }
    if (array_key_exists('reputation', $rewards)) {
      $rows = $rewards['reputation'];
      $valid = is_array($rows) && array_is_list($rows);
      if ($valid) {
        foreach ($rows as $row) {
          if (!is_array($row) || array_key_exists('institution', $row) === FALSE || array_key_exists('amount', $row) === FALSE || array_diff(array_keys($row), ['institution', 'amount']) !== [] || !is_string($row['institution']) || trim($row['institution']) === '' || !is_int($row['amount']) || $row['amount'] === 0) {
            $valid = FALSE;
            break;
          }
        }
      }
      if (!$valid) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.reputation", "Task '$task_id' has invalid rewards.reputation.", 'task', $task_id));
      }
    }
  }

  private function validateStoryImpact(string $task_id, array $story_impact, string $context, array $ctx, array &$findings): void {
    foreach (array_keys($story_impact) as $key) {
      if (!in_array($key, self::STORY_IMPACT_KEYS, TRUE)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$key", "Task '$task_id' has invalid story_impact key '$key'.", 'task', $task_id));
      }
    }
    $targets = [
      'actor' => $ctx['actor_ids'],
      'institution' => $ctx['institution_ids'],
      'faction' => $ctx['faction_ids'],
    ];
    $refs = [
      'actor' => ['actor_id', 'actor', 'actor_ref', 'target_actor', 'target_actor_id'],
      'faction' => ['faction_id', 'faction', 'faction_ref', 'target_faction', 'target_faction_id'],
      'institution' => ['institution_id', 'institution', 'institution_ref', 'target_institution', 'target_institution_id'],
    ];
    foreach (self::STORY_IMPACT_KEYS as $key) {
      if (!array_key_exists($key, $story_impact)) {
        continue;
      }
      $rows = $story_impact[$key];
      if (!is_array($rows) || !array_is_list($rows)) {
        $this->add($findings, $this->finding('quest_metadata_invalid', 'error', "$context.$key", "Task '$task_id' has invalid story_impact.$key.", 'task', $task_id));
        continue;
      }
      foreach ($rows as $idx => $row) {
        if (!is_array($row)) {
          continue;
        }
        $row_path = "$context.$key.$idx";
        foreach ($refs as $type => $keys) {
          foreach ($keys as $ref_key) {
            if (!array_key_exists($ref_key, $row)) {
              continue;
            }
            $values = is_array($row[$ref_key]) ? $row[$ref_key] : [$row[$ref_key]];
            foreach ($values as $value) {
              if (!is_string($value) || trim($value) === '') {
                continue;
              }
              $value = trim($value);
              if (!isset($targets[$type][$value])) {
                $this->add($findings, $this->finding('story_impact_target_unknown', 'error', "$row_path.$ref_key", "Task '$task_id' story impact references unknown $type '$value'.", 'task', $task_id));
              }
            }
          }
        }
        if (isset($row['target_type'], $row['target_id']) && is_string($row['target_type']) && is_string($row['target_id'])) {
          $type = strtolower(trim($row['target_type']));
          $target_id = trim($row['target_id']);
          if (isset($targets[$type]) && $target_id !== '' && !isset($targets[$type][$target_id])) {
            $this->add($findings, $this->finding('story_impact_target_unknown', 'error', "$row_path.target_id", "Task '$task_id' story impact references unknown $type '$target_id'.", 'task', $task_id));
          }
        }
      }
    }
  }

  private function parseCount(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_float($value) && floor($value) === $value) {
      return (int) $value;
    }
    if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
      return (int) trim($value);
    }
    return NULL;
  }

  private function collectSeriesExpectedCount(array $objective): ?int {
    $explicit = $this->parseCount($objective['required'] ?? NULL);
    if ($explicit !== NULL && $explicit > 1) {
      return $explicit;
    }
    $text = strtolower(trim((string) ($objective['description'] ?? $objective['goal_text'] ?? '')));
    if ($text === '') {
      return NULL;
    }
    if (preg_match('/\b(?:all\s+)?(?:collect|gather|pick up)\s+(?:all\s+)?(\d+)\b/u', $text, $matches) === 1
      || preg_match('/\ball\s+(\d+)\b/u', $text, $matches) === 1) {
      return (int) $matches[1];
    }
    $word_to_number = [
      'one' => 1,
      'two' => 2,
      'three' => 3,
      'four' => 4,
      'five' => 5,
      'six' => 6,
      'seven' => 7,
      'eight' => 8,
      'nine' => 9,
      'ten' => 10,
      'eleven' => 11,
      'twelve' => 12,
    ];
    if (preg_match('/\b(?:all\s+)?(?:collect|gather|pick up)\s+(?:all\s+)?([a-z]+)\b/u', $text, $matches) === 1
      || preg_match('/\ball\s+([a-z]+)\b/u', $text, $matches) === 1) {
      $word = $matches[1];
      return $word_to_number[$word] ?? NULL;
    }
    return NULL;
  }

  private function collectSeriesCountForBaseItem(string $item_id, array $objective_by_id): int {
    $item_id = trim($item_id);
    if ($item_id === '') {
      return 0;
    }
    $pattern = '/^' . preg_quote($item_id, '/') . '-([0-9]+)$/';
    $series = [];
    foreach ($objective_by_id as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $type = strtolower(trim((string) ($objective['type'] ?? $objective['objective_type'] ?? '')));
      if (!in_array($type, self::ITEM_TYPES, TRUE)) {
        continue;
      }
      $objective_item = trim((string) ($objective['item'] ?? ''));
      if ($objective_item === '' || preg_match($pattern, $objective_item, $matches) !== 1) {
        continue;
      }
      $series[(int) $matches[1]] = TRUE;
    }
    return count($series);
  }

  /**
   * Build per-task playability from an evaluation pass.
   */
  private function playabilityFromEvaluation(array $payload, array $findings): array {
    $pf = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $tasks = array_values(array_filter(is_array($pf['tasks'] ?? NULL) ? $pf['tasks'] : [], 'is_array'));
    $tasks_by_id = [];
    foreach ($tasks as $task) {
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id !== '' && !isset($tasks_by_id[$task_id])) {
        $tasks_by_id[$task_id] = $task;
      }
    }
    $objectives_key = (!empty($pf['objectives']) && is_array($pf['objectives'])) ? 'objectives' : 'objective_completion_criteria';
    $objectives = array_values(array_filter(is_array($pf[$objectives_key] ?? NULL) ? $pf[$objectives_key] : [], 'is_array'));

    // Collect findings per task for missing codes owned by validation.
    $findings_by_task = [];
    foreach ($findings as $finding) {
      $ref = $finding['object_ref'] ?? [];
      if (($ref['type'] ?? '') === 'task' && ($ref['id'] ?? '') !== '') {
        $findings_by_task[$ref['id']][] = $finding;
      }
      elseif (($ref['type'] ?? '') === 'approach') {
        foreach ($tasks_by_id as $tid => $task) {
          foreach ((array) ($task['approaches'] ?? []) as $approach) {
            if (is_array($approach) && trim((string) ($approach['approach_id'] ?? '')) === (string) ($ref['id'] ?? '')) {
              $findings_by_task[$tid][] = $finding;
            }
          }
        }
      }
      elseif (($ref['type'] ?? '') === 'objective' && ($ref['id'] ?? '') !== '') {
        foreach ($objectives as $objective) {
          if (trim((string) ($objective['objective_id'] ?? '')) === $ref['id']) {
            $owner = trim((string) ($objective['task_id'] ?? ''));
            if ($owner !== '') {
              $findings_by_task[$owner][] = $finding;
            }
          }
        }
      }
    }

    $result = [];
    $playable_count = 0;
    foreach ($tasks_by_id as $task_id => $task) {
      $goal = trim((string) ($task['goal_text'] ?? ''));
      if (isset($task['goal']) && is_array($task['goal']) && isset($task['goal']['text'])) {
        $goal = trim((string) $task['goal']['text']);
      }
      $goal_ok = $goal !== '';
      $assigned = [];
      foreach ($objectives as $objective) {
        if (trim((string) ($objective['task_id'] ?? '')) === $task_id) {
          $oid = trim((string) ($objective['objective_id'] ?? ''));
          if ($oid !== '') {
            $assigned[$oid] = $objective;
          }
        }
      }
      $approaches = is_array($task['approaches'] ?? NULL) ? array_values(array_filter($task['approaches'], 'is_array')) : [];
      $path_ok = $approaches !== [] || $assigned !== [];
      if ($approaches !== []) {
        foreach ($approaches as $approach) {
          $oids = is_string($approach['objective_ids'] ?? NULL)
            ? [$approach['objective_ids']]
            : (is_array($approach['objective_ids'] ?? NULL) ? $approach['objective_ids'] : []);
          $oids = array_values(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $oids), static fn(string $v): bool => $v !== ''));
          if ($oids === []) {
            $path_ok = FALSE;
            break;
          }
          foreach ($oids as $oid) {
            if (!isset($assigned[$oid])) {
              $path_ok = FALSE;
              break 2;
            }
          }
        }
      }

      $blocking = [];
      $findings_for_task = $findings_by_task[$task_id] ?? [];
      foreach ($findings_for_task as $finding) {
        $severity = $finding['severity'] ?? '';
        if ($severity !== 'error') {
          continue;
        }
        $code = (string) ($finding['code'] ?? '');
        if (in_array($code, ['quest_metadata_invalid', 'prerequisite_item_unknown', 'reward_item_spec_missing', 'story_impact_target_unknown'], TRUE)) {
          continue;
        }
        $blocking[$code] = TRUE;
      }
      $objective_blocking = FALSE;
      foreach ($assigned as $oid => $objective) {
        foreach ($findings_for_task as $finding) {
          if (($finding['severity'] ?? '') !== 'error') {
            continue;
          }
          $ref = $finding['object_ref'] ?? [];
          if (($ref['type'] ?? '') === 'objective' && ($ref['id'] ?? '') === $oid) {
            $objective_blocking = TRUE;
            $blocking[(string) ($finding['code'] ?? 'objective_invalid')] = TRUE;
          }
        }
      }

      $playable = $goal_ok && $path_ok && !$objective_blocking
        && !isset($blocking['task_goal_missing'])
        && !isset($blocking['task_goal_without_approach'])
        && !isset($blocking['approach_without_objectives'])
        && !isset($blocking['approach_objective_task_mismatch'])
        && $assigned !== [];

      $checks = 2 + count($approaches) + count($assigned);
      $satisfied = ($goal_ok ? 1 : 0) + ($path_ok ? 1 : 0);
      if ($approaches !== []) {
        foreach ($approaches as $approach) {
          $oids = is_string($approach['objective_ids'] ?? NULL)
            ? [$approach['objective_ids']]
            : (is_array($approach['objective_ids'] ?? NULL) ? $approach['objective_ids'] : []);
          $oids = array_values(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $oids), static fn(string $v): bool => $v !== ''));
          $ok = $oids !== [];
          foreach ($oids as $oid) {
            if (!isset($assigned[$oid])) {
              $ok = FALSE;
            }
          }
          $satisfied += $ok ? 1 : 0;
        }
      }
      foreach (array_keys($assigned) as $oid) {
        $ok = TRUE;
        foreach ($findings_for_task as $finding) {
          $ref = $finding['object_ref'] ?? [];
          if (($finding['severity'] ?? '') === 'error' && ($ref['type'] ?? '') === 'objective' && ($ref['id'] ?? '') === $oid) {
            $ok = FALSE;
            break;
          }
        }
        $satisfied += $ok ? 1 : 0;
      }

      if (!$goal_ok) {
        $blocking['task_goal_missing'] = TRUE;
      }
      if (!$path_ok) {
        if ($goal_ok) {
          $blocking['task_goal_without_approach'] = TRUE;
        }
        else {
          $blocking['task_goal_without_approach'] = TRUE;
        }
      }

      $percent = $playable ? 100 : ($checks > 0 ? (int) floor(($satisfied / $checks) * 100) : 0);
      $result[$task_id] = [
        'playable' => $playable,
        'completion_percent' => max(0, min(100, $percent)),
        'missing' => array_values(array_keys($blocking)),
      ];
      if ($playable) {
        $playable_count++;
      }
    }

    $total = count($result);
    $playable_tasks = [];
    foreach ($result as $task_id => $entry) {
      if ($entry['playable']) {
        $playable_tasks[] = (string) $task_id;
      }
    }

    return [
      'task_playability' => $result,
      'playable_tasks' => $playable_tasks,
      'completeness_percent' => $total > 0 ? (int) floor(($playable_count / $total) * 100) : 0,
    ];
  }

}
