<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Centralizes deterministic objective type and completion behavior.
 */
class ObjectiveTypeService {

  private const COMPLETION_KINDS = ['count', 'flag', 'all_children'];

  /**
   * Canonical order for objective row types authored by storyline consumers.
   */
  public const AUTHORING_TYPE_ORDER = ['collect', 'kill', 'investigate', 'interact', 'explore', 'escort', 'composite'];

  /**
   * Actor-target types that accept anchored entities instead of roster actors.
   */
  public const ANCHORED_ACTOR_TARGET_TYPES = ['interact', 'investigate'];

  /**
   * Fallback inventories used only when no catalog or pinned registry is set.
   */
  public const FALLBACK_PLAYER_INTERACTION_TYPES = ['interact', 'collect', 'explore', 'escort', 'investigate', 'kill'];
  public const FALLBACK_SUPPORTS_CHILDREN_TYPES = ['composite', 'escort'];
  public const FALLBACK_COMPLETION_KINDS = ['count', 'flag', 'all_children'];
  public const FALLBACK_STRICT_ACTOR_TARGET_TYPES = ['kill', 'escort'];
  public const FALLBACK_ANCHORED_TARGET_TYPES = ['interact', 'investigate'];
  public const FALLBACK_ACTOR_TARGET_TYPES = ['kill', 'interact', 'investigate', 'escort'];

  /**
   * Captured objective type registry payload for historical replay.
   */
  protected ?array $objectiveTypeRegistry = NULL;

  public function __construct(
    protected ?CanonicalCatalogService $catalog = NULL,
  ) {}

  /**
   * Captures registry content for a candidate, not publication attestation.
   */
  public function describeStorylineObjectiveTypeSource(StateValidationService $validation): array {
    $snapshot = [
      'schema_version' => 'storyline-objective-type-source-v1',
      'registry' => $this->loadObjectiveTypeRegistry(TRUE),
    ];
    $pin = [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
    $this->withStorylineObjectiveTypeSource($pin, $validation);
    return $pin;
  }

  /**
   * Creates an isolated objective authority using a verified captured source.
   *
   * The caller must establish publication attestation and quarantine.
   */
  public function withStorylineObjectiveTypeSource(array $pin, StateValidationService $validation): self {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if (!is_array($snapshot) || ($snapshot['schema_version'] ?? NULL) !== 'storyline-objective-type-source-v1'
      || !is_array($snapshot['registry'] ?? NULL)
      || !is_array($snapshot['registry']['objective_options'] ?? NULL)
      || !array_is_list($snapshot['registry']['objective_options'])
      || $snapshot['registry']['objective_options'] === []
      || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_objective_type_source_invalid');
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_objective_type_source_integrity_invalid');
    }
    $result = $validation->validateObjectiveTypeOptions($snapshot['registry']);
    if (empty($result['valid'])) {
      throw new \UnexpectedValueException('storyline_objective_type_source_invalid');
    }
    $service = clone $this;
    $service->objectiveTypeRegistry = $snapshot['registry'];
    return $service;
  }

  /**
   * Return the canonical objective type options.
   */
  public function getObjectiveTypeOptions(): array {
    $registry = $this->loadObjectiveTypeRegistry(TRUE);
    return array_values(array_filter(is_array($registry['objective_options'] ?? NULL) ? $registry['objective_options'] : [], 'is_array'));
  }

  /**
   * Return objective type options with catalog status and handler metadata.
   */
  public function getObjectiveTypeOptionsWithMetadata(bool $include_deprecated = TRUE): array {
    $options = [];
    foreach ($this->getObjectiveTypeCatalogItems($include_deprecated) as $item) {
      $option = $item['definition'];
      $option['status'] = $item['status'];
      $option['deprecated'] = $this->isDeprecatedStatus($item['status']);
      $option['handler'] = $item['handler'];
      $options[] = $option;
    }
    return $options;
  }

  /**
   * Return the objective type catalog entries with status and handler.
   *
   * @return array<int, array<string, mixed>>
   */
  public function getObjectiveTypeCatalog(bool $include_deprecated = TRUE): array {
    return $this->getObjectiveTypeCatalogItems($include_deprecated);
  }

  /**
   * Return normalized catalog items with status, handler, and definition.
   */
  public function getObjectiveTypeCatalogItems(bool $include_deprecated = TRUE): array {
    $items = [];
    if ($this->objectiveTypeRegistry !== NULL) {
      foreach ((array) ($this->objectiveTypeRegistry['objective_options'] ?? []) as $option) {
        if (!is_array($option)) {
          continue;
        }
        $handler = is_string($option['handler'] ?? NULL) ? $option['handler'] : ($option['status_check']['mode'] ?? NULL);
        unset($option['handler']);
        $items[] = [
          'entry_key' => strtolower(trim((string) ($option['type'] ?? ''))),
          'label' => (string) ($option['label'] ?? ''),
          'description' => $option['description'] ?? NULL,
          'sort_order' => 0,
          'status' => 'pinned',
          'handler' => is_string($handler) ? $handler : NULL,
          'definition' => $option,
        ];
      }
      return $items;
    }
    if ($this->catalog !== NULL) {
      foreach ($this->catalog->entries(CanonicalCatalogService::SET_OBJECTIVE_TYPES, $include_deprecated) as $entry) {
        $payload = $entry['payload'] ?? NULL;
        if (!is_array($payload)) {
          throw new \UnexpectedValueException('objective_type_catalog_payload_invalid:' . ($entry['entry_key'] ?? ''));
        }
        $handler = is_string($payload['handler'] ?? NULL) ? $payload['handler'] : ($payload['status_check']['mode'] ?? NULL);
        unset($payload['handler']);
        $items[] = [
          'entry_key' => (string) ($entry['entry_key'] ?? ($payload['type'] ?? '')),
          'label' => (string) ($entry['label'] ?? ($payload['label'] ?? '')),
          'description' => $entry['description'] ?? ($payload['description'] ?? NULL),
          'sort_order' => (int) ($entry['sort_order'] ?? 0),
          'status' => (string) ($entry['status'] ?? 'active'),
          'handler' => is_string($handler) ? $handler : NULL,
          'definition' => $payload,
        ];
      }
      return $items;
    }
    throw new \LogicException('objective_type_canonical_catalog_missing');
  }

  /**
   * Determine whether a status denies new authoring acceptance.
   */
  protected function isDeprecatedStatus(string $status): bool {
    return in_array($status, ['deprecated', 'retired'], TRUE);
  }

  /**
   * Locate the catalog item for a canonical type or alias.
   */
  protected function findObjectiveTypeItem(string $type, bool $include_deprecated = TRUE): ?array {
    $normalized = strtolower(trim($type));
    if ($normalized === '') {
      return NULL;
    }
    foreach ($this->getObjectiveTypeCatalogItems($include_deprecated) as $item) {
      $definition = $item['definition'];
      $canonical = strtolower(trim((string) ($definition['type'] ?? '')));
      if ($canonical === $normalized || strtolower(trim((string) ($definition['entry_key'] ?? ''))) === $normalized) {
        return $item;
      }
      foreach ((array) ($definition['aliases'] ?? []) as $alias) {
        if (strtolower(trim((string) $alias)) === $normalized) {
          return $item;
        }
      }
    }
    return NULL;
  }

  /**
   * Return active, authorable row objective type slugs from the catalog.
   */
  public function getAuthoringObjectiveTypeSlugs(): array {
    $active = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      $status = $item['status'];
      $definition = $item['definition'];
      if ($this->isDeprecatedStatus($status)) {
        continue;
      }
      $type = strtolower(trim((string) ($definition['type'] ?? '')));
      $nested_only = ($definition['status_check']['mode'] ?? NULL) === 'all_children'
        || ($definition['default_completion_criteria']['kind'] ?? NULL) === 'all_children';
      if ($nested_only && $type !== 'composite') {
        continue;
      }
      if ($type !== '') {
        $active[] = $type;
      }
    }
    $ordered = [];
    foreach (self::AUTHORING_TYPE_ORDER as $type) {
      if (in_array($type, $active, TRUE)) {
        $ordered[] = $type;
      }
    }
    foreach ($active as $type) {
      if (!in_array($type, $ordered, TRUE)) {
        $ordered[] = $type;
      }
    }
    return $ordered;
  }

  /**
   * Determine whether a type is active for new authoring.
   */
  public function isAuthoringObjectiveType(string $type): bool {
    return in_array(strtolower(trim($type)), $this->getAuthoringObjectiveTypeSlugs(), TRUE);
  }

  /**
   * Return deprecated or retired objective type slugs.
   */
  public function getDeprecatedObjectiveTypes(): array {
    $types = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      if ($this->isDeprecatedStatus($item['status'])) {
        $type = strtolower(trim((string) ($item['definition']['type'] ?? $item['entry_key'])));
        if ($type !== '') {
          $types[] = $type;
        }
      }
    }
    return $types;
  }

  /**
   * Return the catalog status for a type or alias.
   */
  public function getObjectiveTypeStatus(string $type): ?string {
    return $this->findObjectiveTypeItem($type, TRUE)['status'] ?? NULL;
  }

  /**
   * Determine whether a type or alias is deprecated or retired.
   */
  public function isObjectiveTypeDeprecated(string $type): bool {
    $status = $this->getObjectiveTypeStatus($type);
    return $status !== NULL && $this->isDeprecatedStatus($status);
  }

  /**
   * Return active player-interaction objective type slugs.
   */
  public function getPlayerInteractionTypes(): array {
    $types = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      $definition = $item['definition'];
      if ($this->isDeprecatedStatus($item['status'])) {
        continue;
      }
      if (($definition['status_check']['mode'] ?? NULL) === 'all_children') {
        continue;
      }
      $type = strtolower(trim((string) ($definition['type'] ?? '')));
      if ($type !== '') {
        $types[] = $type;
      }
    }
    return $types;
  }

  /**
   * Return objective types whose definitions support nested children.
   */
  public function getSupportsChildrenTypes(bool $include_deprecated = TRUE): array {
    $types = [];
    foreach ($this->getObjectiveTypeCatalogItems($include_deprecated) as $item) {
      if (($item['definition']['supports_children'] ?? FALSE) === TRUE) {
        $type = strtolower(trim((string) ($item['definition']['type'] ?? $item['entry_key'])));
        if ($type !== '') {
          $types[] = $type;
        }
      }
    }
    return $types;
  }

  /**
   * Return objective types that declare an actor or anchored target field.
   */
  public function getObjectiveTargetTypes(): array {
    $types = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      $target_fields = (array) ($item['definition']['object_contract']['target_fields'] ?? []);
      if (in_array('target', array_map('strval', $target_fields), TRUE)) {
        $type = strtolower(trim((string) ($item['definition']['type'] ?? $item['entry_key'])));
        if ($type !== '') {
          $types[] = $type;
        }
      }
    }
    return $types;
  }

  /**
   * Return target-bearing types that require roster actors.
   */
  public function getStrictActorTargetTypes(): array {
    return array_values(array_filter(
      $this->getObjectiveTargetTypes(),
      fn(string $type): bool => !in_array($type, self::ANCHORED_ACTOR_TARGET_TYPES, TRUE),
    ));
  }

  /**
   * Return target-bearing types that accept anchored entities.
   */
  public function getAnchoredTargetTypes(): array {
    return array_values(array_filter(
      $this->getObjectiveTargetTypes(),
      fn(string $type): bool => in_array($type, self::ANCHORED_ACTOR_TARGET_TYPES, TRUE),
    ));
  }

  /**
   * Return supported completion criteria kinds from the catalog.
   */
  public function getCompletionKinds(): array {
    $kinds = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      $kind = $item['definition']['status_check']['mode'] ?? NULL;
      if (is_string($kind) && $kind !== '' && !in_array($kind, $kinds, TRUE)) {
        $kinds[] = $kind;
      }
    }
    return $kinds !== [] ? $kinds : self::COMPLETION_KINDS;
  }

  /**
   * Return the runtime handler map for all catalog objective types.
   */
  public function getObjectiveTypeHandlerMap(): array {
    $map = [];
    foreach ($this->getObjectiveTypeCatalogItems(TRUE) as $item) {
      $type = strtolower(trim((string) ($item['definition']['type'] ?? $item['entry_key'])));
      if ($type !== '' && is_string($item['handler']) && $item['handler'] !== '') {
        $map[$type] = $item['handler'];
      }
    }
    return $map;
  }

  /**
   * Return the runtime handler for one objective type.
   */
  public function getObjectiveTypeHandler(string $type): ?string {
    $item = $this->findObjectiveTypeItem($type, TRUE);
    if ($item === NULL) {
      return NULL;
    }
    return $item['handler'];
  }

  /**
   * Return current catalog provenance for objective-type consumers.
   */
  public function describeObjectiveTypeCatalogProvenance(): array {
    if ($this->catalog !== NULL) {
      $set = $this->catalog->set(CanonicalCatalogService::SET_OBJECTIVE_TYPES);
      return [
        'source' => 'catalog',
        'set_key' => CanonicalCatalogService::SET_OBJECTIVE_TYPES,
        'set_version' => $set['set_version'] ?? NULL,
        'schema_version' => $set['schema_version'] ?? NULL,
        'source_hash' => $set['source_hash'] ?? NULL,
        'published_at' => $set['published_at'] ?? NULL,
      ];
    }
    $registry = $this->loadObjectiveTypeRegistry(TRUE);
    return [
      'source' => 'pinned',
      'set_key' => CanonicalCatalogService::SET_OBJECTIVE_TYPES,
      'set_version' => NULL,
      'schema_version' => $registry['schema_version'] ?? NULL,
      'source_hash' => NULL,
      'published_at' => NULL,
    ];
  }

  /**
   * Report explicit staleness for recorded catalog bindings without remapping.
   */
  public function describeObjectiveTypeCatalogStaleness(?string $recorded_set_version, ?string $recorded_schema_version, ?string $recorded_source_hash): array {
    $current = $this->describeObjectiveTypeCatalogProvenance();
    $reasons = [];
    if ($current['source'] === 'pinned') {
      return [
        'status' => 'pinned_replay',
        'stale' => FALSE,
        'remapped' => FALSE,
        'recorded' => [
          'set_version' => $recorded_set_version,
          'schema_version' => $recorded_schema_version,
          'source_hash' => $recorded_source_hash,
        ],
        'current' => $current,
        'reasons' => [],
      ];
    }
    if ($recorded_set_version === NULL || $recorded_set_version === '') {
      $reasons[] = 'set_version_missing';
    }
    elseif ($recorded_set_version !== $current['set_version']) {
      $reasons[] = 'set_version_mismatch';
    }
    if ($recorded_schema_version === NULL || $recorded_schema_version === '') {
      $reasons[] = 'schema_version_missing';
    }
    elseif ($recorded_schema_version !== $current['schema_version']) {
      $reasons[] = 'schema_version_mismatch';
    }
    if ($recorded_source_hash === NULL || $recorded_source_hash === '') {
      $reasons[] = 'source_hash_missing';
    }
    elseif (!hash_equals((string) $current['source_hash'], $recorded_source_hash)) {
      $reasons[] = 'source_hash_mismatch';
    }
    return [
      'status' => $reasons === [] ? 'current' : 'stale',
      'stale' => $reasons !== [],
      'remapped' => FALSE,
      'recorded' => [
        'set_version' => $recorded_set_version,
        'schema_version' => $recorded_schema_version,
        'source_hash' => $recorded_source_hash,
      ],
      'current' => $current,
      'reasons' => $reasons,
    ];
  }

  /**
   * Read and validate a historical objective-type catalog version verbatim.
   */
  public function readObjectiveTypeCatalogVersion(string $set_version, StateValidationService $validation, bool $include_deprecated = TRUE): array {
    if ($this->catalog === NULL || !method_exists($this->catalog, 'setVersion') || !method_exists($this->catalog, 'entriesForVersion')) {
      throw new \LogicException('objective_type_catalog_history_unavailable');
    }
    $set = $this->catalog->setVersion(CanonicalCatalogService::SET_OBJECTIVE_TYPES, $set_version);
    $options = [];
    foreach ($this->catalog->entriesForVersion(CanonicalCatalogService::SET_OBJECTIVE_TYPES, $set_version, $include_deprecated) as $entry) {
      $payload = $entry['payload'] ?? NULL;
      if (!is_array($payload)) {
        throw new \UnexpectedValueException('objective_type_catalog_payload_invalid:' . ($entry['entry_key'] ?? ''));
      }
      unset($payload['handler']);
      $options[] = $payload;
    }
    $registry = [
      'schema_version' => $set['schema_version'] ?? NULL,
      'objective_options' => $options,
    ];
    $result = $validation->validateObjectiveTypeOptions($registry);
    if (empty($result['valid'])) {
      throw new \UnexpectedValueException('objective_type_catalog_version_invalid:' . $set_version);
    }
    return [
      'set_key' => CanonicalCatalogService::SET_OBJECTIVE_TYPES,
      'set_version' => $set_version,
      'schema_version' => $registry['schema_version'],
      'source_hash' => $set['source_hash'] ?? NULL,
      'registry' => $registry,
    ];
  }

  /**
   * Return the canonical definition for one objective type.
   */
  public function getObjectiveTypeDefinition(string $type): array {
    $normalized_type = strtolower(trim($type));
    foreach ($this->getObjectiveTypeOptions() as $option) {
      $canonical_type = strtolower(trim((string) ($option['type'] ?? '')));
      if ($canonical_type === '') {
        continue;
      }
      if ($canonical_type === $normalized_type) {
        return $option;
      }
      foreach ((array) ($option['aliases'] ?? []) as $alias) {
        if (strtolower(trim((string) $alias)) === $normalized_type) {
          return $option;
        }
      }
    }

    return [];
  }

  /**
   * Validate a single objective definition against the strict contract.
   *
   * @return array<int, string>
   *   Validation errors.
   */
  public function validateObjectiveDefinition(array $objective, string $path = 'objective'): array {
    $seen_ids = [];
    return $this->validateObjectiveNode($objective, $path, [], $seen_ids);
  }

  /**
   * Validate one objective node, including inline composite children.
   *
   * @param array<string, bool> $ancestor_ids
   * @param array<string, bool> $seen_ids
   *
   * @return array<int, string>
   *   Validation errors.
   */
  private function validateObjectiveNode(array $objective, string $path, array $ancestor_ids, array &$seen_ids): array {
    $errors = [];
    $type = trim((string) ($objective['type'] ?? ''));
    if ($type === '') {
      $errors[] = "{$path}: missing required field type";
      return $errors;
    }

    $definition = $this->getObjectiveTypeDefinition($type);
    if ($definition === []) {
      $errors[] = "{$path}: unsupported objective type {$type}";
      return $errors;
    }
    $canonical_type = strtolower(trim((string) ($definition['type'] ?? $type)));

    foreach ((array) ($definition['object_contract']['required_fields'] ?? []) as $field) {
      $value = $objective[$field] ?? NULL;
      if (($field === 'location' || $field === 'destination')
        && ($value === NULL || $value === '')) {
        $value = $objective['location_id'] ?? NULL;
      }
      $is_empty_array = is_array($value) && $value === [];
      if ($value === NULL || $value === '' || $is_empty_array) {
        $errors[] = "{$path}: missing required field {$field}";
      }
    }

    $errors = array_merge($errors, $this->validateObjectiveResolutionTargets($objective, $path));

    if (!array_key_exists('completion_criteria', $objective) || !is_array($objective['completion_criteria'])) {
      $errors[] = "{$path}: missing required field completion_criteria";
    }
    elseif ($canonical_type === 'composite' && ($objective['completion_criteria']['kind'] ?? '') !== 'all_children') {
      $errors[] = "{$path}: composite objective completion_criteria.kind must be all_children";
    }

    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $raw_children = $objective['children'] ?? NULL;
    $children_present = $raw_children !== NULL && $raw_children !== '' && $raw_children !== [];
    if ($canonical_type === 'composite') {
      if (!is_array($raw_children) || $raw_children === []) {
        $errors[] = "{$path}: composite objective requires at least one child objective";
        return $errors;
      }
      if ($objective_id !== '') {
        $ancestor_ids[$objective_id] = TRUE;
      }
      foreach ($raw_children as $index => $child_objective) {
        $child_path = "{$path}.children[{$index}]";
        if (!is_array($child_objective)) {
          $errors[] = "{$child_path}: child objective must be an object";
          continue;
        }
        $child_id = trim((string) ($child_objective['objective_id'] ?? ''));
        if ($child_id !== '') {
          if (isset($ancestor_ids[$child_id])) {
            $errors[] = "{$child_path}: cyclic child ownership for objective {$child_id}";
          }
          elseif (isset($seen_ids[$child_id])) {
            $errors[] = "{$child_path}: duplicate child objective_id {$child_id}";
          }
          $seen_ids[$child_id] = TRUE;
        }
        $errors = array_merge($errors, $this->validateObjectiveNode($child_objective, $child_path, $ancestor_ids, $seen_ids));
      }
      return $errors;
    }

    if ($children_present) {
      if (!is_array($raw_children)) {
        $errors[] = "{$path}: objective type {$type} does not support children";
      }
      elseif (empty($definition['supports_children'])) {
        $errors[] = "{$path}: objective type {$type} does not support children";
      }
      else {
        if ($objective_id !== '') {
          $ancestor_ids[$objective_id] = TRUE;
        }
        foreach ($raw_children as $index => $child_objective) {
          $child_path = "{$path}.children[{$index}]";
          if (!is_array($child_objective)) {
            $errors[] = "{$child_path}: child objective must be an object";
            continue;
          }
          $child_id = trim((string) ($child_objective['objective_id'] ?? ''));
          if ($child_id !== '') {
            if (isset($ancestor_ids[$child_id])) {
              $errors[] = "{$child_path}: cyclic child ownership for objective {$child_id}";
            }
            elseif (isset($seen_ids[$child_id])) {
              $errors[] = "{$child_path}: duplicate child objective_id {$child_id}";
            }
            $seen_ids[$child_id] = TRUE;
          }
          $errors = array_merge($errors, $this->validateObjectiveNode($child_objective, $child_path, $ancestor_ids, $seen_ids));
        }
      }
    }

    return $errors;
  }

  /**
   * Validate a phased objective definition payload.
   *
   * @return array<int, string>
   *   Validation errors.
   */
  public function validateObjectivePhases(array $phases, string $path = 'objectives_schema'): array {
    $errors = [];
    $seen_ids = [];
    foreach ($phases as $phase_index => $phase) {
      if (!is_array($phase)) {
        $errors[] = "{$path}[{$phase_index}]: phase must be an object";
        continue;
      }
      if (!isset($phase['phase'])) {
        $errors[] = "{$path}[{$phase_index}]: missing required field phase";
      }
      if (!is_array($phase['objectives'] ?? NULL)) {
        $errors[] = "{$path}[{$phase_index}]: missing required field objectives";
        continue;
      }
      foreach ($phase['objectives'] as $objective_index => $objective) {
        if (!is_array($objective)) {
          $errors[] = "{$path}[{$phase_index}].objectives[{$objective_index}]: objective must be an object";
          continue;
        }
        $objective_path = "{$path}[{$phase_index}].objectives[{$objective_index}]";
        $objective_id = trim((string) ($objective['objective_id'] ?? ''));
        if ($objective_id !== '') {
          if (isset($seen_ids[$objective_id])) {
            $errors[] = "{$objective_path}: duplicate objective_id {$objective_id}";
          }
          $seen_ids[$objective_id] = TRUE;
        }
        $errors = array_merge($errors, $this->validateObjectiveNode($objective, $objective_path, [], $seen_ids));
      }
    }

    return $errors;
  }

  /**
   * Assert a phased objective payload conforms to the strict contract.
   */
  public function assertObjectivePhases(array $phases, string $path = 'objectives_schema'): void {
    $errors = $this->validateObjectivePhases($phases, $path);
    if ($errors !== []) {
      throw new \InvalidArgumentException(implode('; ', $errors));
    }
  }

  /**
   * Determine the normalized objective type for an objective payload.
   */
  public function determineObjectiveType(array $objective): string {
    $type = trim((string) ($objective['type'] ?? ''));
    if ($type !== '') {
      $definition = $this->getObjectiveTypeDefinition($type);
      if ($definition !== []) {
        return strtolower(trim((string) ($definition['type'] ?? $type)));
      }
      return match (strtolower($type)) {
        'travel' => 'explore',
        default => strtolower($type),
      };
    }

    $children = $this->extractNestedObjectiveDefinitions($objective);
    if ($children !== []) {
      return 'composite';
    }
    if (!empty($objective['item'])) {
      return 'collect';
    }
    if (!empty($objective['destination']) || array_key_exists('npc_id', $objective)) {
      return 'escort';
    }
    if (!empty($objective['location']) || !empty($objective['location_id']) || array_key_exists('discovered', $objective)) {
      return 'explore';
    }
    if (isset($objective['target_count'])) {
      return 'investigate';
    }

    return 'interact';
  }

  /**
   * Return nested child-objective definitions from any supported objective shape.
   */
  public function extractNestedObjectiveDefinitions(array $objective): array {
    $children = [];
    if (!is_array($objective['children'] ?? NULL)) {
      return $children;
    }
    foreach ($objective['children'] as $child_objective) {
      if (is_array($child_objective)) {
        $children[] = $child_objective;
      }
    }

    return $children;
  }

  /**
   * Reject objective targets that only act as indefinite placeholder handoffs.
   *
   * @return array<int, string>
   *   Validation errors.
   */
  protected function validateObjectiveResolutionTargets(array $objective, string $path): array {
    $errors = [];
    foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
      $value = strtolower(trim((string) ($objective[$field] ?? '')));
      if ($value === 'next_story_location') {
        $errors[] = "{$path}: placeholder handoff target next_story_location is not allowed; move downstream travel into a separate quest or storyline";
      }
    }

    return $errors;
  }

  /**
   * Normalize objective completion criteria into a stable contract.
   */
  public function normalizeCompletionCriteria(mixed $criteria, array $objective): array {
    $default = $this->buildDefaultCompletionCriteria($objective);
    if (!is_array($criteria)) {
      return $default;
    }

    $kind = strtolower(trim((string) ($criteria['kind'] ?? $default['kind'] ?? 'flag')));
    if (!in_array($kind, $this->getCompletionKinds(), TRUE)) {
      throw new \InvalidArgumentException('objective_completion_kind_unknown:' . $kind);
    }

    $normalized = [
      'kind' => $kind,
      'metric' => trim((string) ($criteria['metric'] ?? $default['metric'] ?? 'completed')) ?: (string) ($default['metric'] ?? 'completed'),
      'description' => trim((string) ($criteria['description'] ?? $default['description'] ?? 'Complete this objective.')) ?: (string) ($default['description'] ?? 'Complete this objective.'),
    ];

    if ($kind === 'count') {
      $normalized['target_count'] = max(1, (int) ($criteria['target_count'] ?? $objective['target_count'] ?? $default['target_count'] ?? 1));
    }
    else {
      $normalized['required_value'] = array_key_exists('required_value', $criteria)
        ? !empty($criteria['required_value'])
        : (bool) ($default['required_value'] ?? TRUE);
    }

    return $normalized;
  }

  /**
   * Build default completion rules for one objective node.
   */
  public function buildDefaultCompletionCriteria(array $objective): array {
    if ($this->extractNestedObjectiveDefinitions($objective) !== []) {
      $composite_definition = $this->getObjectiveTypeDefinition('composite');
      $composite_criteria = is_array($composite_definition['default_completion_criteria'] ?? NULL)
        ? $composite_definition['default_completion_criteria']
        : [];
      if ($composite_criteria !== []) {
        return $composite_criteria;
      }
      return [
        'kind' => 'all_children',
        'metric' => 'children_completed',
        'required_value' => TRUE,
        'description' => 'Complete all nested objectives.',
      ];
    }

    $type = $this->determineObjectiveType($objective);
    $definition = $this->getObjectiveTypeDefinition($type);
    $criteria = is_array($definition['default_completion_criteria'] ?? NULL) ? $definition['default_completion_criteria'] : [];
    if ($criteria === []) {
      $criteria = [
        'kind' => 'flag',
        'metric' => 'completed',
        'required_value' => TRUE,
        'description' => 'Mark this objective complete.',
      ];
    }
    if (($criteria['kind'] ?? '') === 'count') {
      $criteria['target_count'] = max(1, (int) ($objective['target_count'] ?? $criteria['target_count'] ?? 1));
    }
    return $criteria;
  }

  /**
   * Apply progress to a single objective node.
   */
  public function applyProgress(array &$objective, int $progress): void {
    $definition = $this->getObjectiveTypeDefinition($this->determineObjectiveType($objective));
    $status_check = is_array($definition['status_check'] ?? NULL) ? $definition['status_check'] : [];
    $mode = strtolower(trim((string) ($status_check['mode'] ?? 'flag')));

    switch ($mode) {
      case 'count':
        $target_field = trim((string) ($status_check['target_field'] ?? 'target_count')) ?: 'target_count';
        $target_count = max(1, (int) ($objective['target_count'] ?? 1));
        if ($target_field !== 'target_count' && isset($objective[$target_field])) {
          $target_count = max(1, (int) $objective[$target_field]);
        }
        $current_count = (int) ($objective['current'] ?? 0);
        $objective['current'] = min($current_count + $progress, $target_count);
        break;

      case 'all_children':
      case 'flag':
        $metric = trim((string) ($status_check['metric'] ?? 'completed')) ?: 'completed';
        $objective[$metric] = TRUE;
        break;

      default:
        throw new \LogicException(
          'objective_status_check_mode_unknown:' . $this->determineObjectiveType($objective) . ':' . $mode
        );
    }
  }

  /**
   * Refresh the computed completion state for one objective node.
   */
  public function refreshCompletion(array &$objective): bool {
    $children = &$this->getObjectiveChildren($objective);
    foreach ($children as &$child_objective) {
      if (is_array($child_objective)) {
        $this->refreshCompletion($child_objective);
      }
    }

    $criteria = $this->normalizeCompletionCriteria($objective['completion_criteria'] ?? [], $objective);
    $objective['type'] = $this->determineObjectiveType($objective);
    $objective['completion_criteria'] = $criteria;

    $completed = FALSE;
    switch ($criteria['kind']) {
      case 'count':
        $target_count = max(1, (int) ($criteria['target_count'] ?? $objective['target_count'] ?? 1));
        $objective['target_count'] = $target_count;
        $completed = (int) ($objective['current'] ?? 0) >= $target_count;
        break;

      case 'all_children':
        $completed = $children !== [] && $this->areObjectiveCollectionCompleted($children);
        break;

      default:
        $metric = (string) ($criteria['metric'] ?? 'completed');
        $required_value = (bool) ($criteria['required_value'] ?? TRUE);
        $completed = !empty($objective[$metric]) === $required_value;
        break;
    }

    $objective['completed'] = $completed;
    return $completed;
  }

  /**
   * Determine whether every objective in a collection is complete.
   */
  public function areObjectiveCollectionCompleted(array $objectives): bool {
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      if (empty($objective['completed'])) {
        return FALSE;
      }
    }

    return $objectives !== [];
  }

  /**
   * Return nested objective children by reference.
   */
  protected function &getObjectiveChildren(array &$objective): array {
    if (!isset($objective['children']) || !is_array($objective['children'])) {
      $objective['children'] = [];
    }

    return $objective['children'];
  }

  /**
   * Load the objective type registry from the captured pin or the catalog.
   */
  protected function loadObjectiveTypeRegistry(bool $include_deprecated = FALSE): array {
    if ($this->objectiveTypeRegistry !== NULL) {
      return $this->objectiveTypeRegistry;
    }
    if ($this->catalog === NULL) {
      throw new \LogicException('objective_type_canonical_catalog_missing');
    }
    $set = $this->catalog->set(CanonicalCatalogService::SET_OBJECTIVE_TYPES);
    $options = [];
    foreach ($this->catalog->entries(CanonicalCatalogService::SET_OBJECTIVE_TYPES, $include_deprecated) as $entry) {
      $payload = $entry['payload'];
      if (!is_array($payload)) {
        throw new \UnexpectedValueException('objective_type_catalog_payload_invalid:' . $entry['entry_key']);
      }
      unset($payload['handler']);
      $options[] = $payload;
    }
    return [
      'schema_version' => $set['schema_version'],
      'objective_options' => $options,
    ];
  }

}
