<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-033 district receipt to object binding index.
 *
 * Builds a deterministic lookup index of district, dungeon, room, actor, item,
 * and H14 (resolution 14) identifiers from a district generation receipt plus
 * supplied child artifacts, preview, room generation, dungeon plan, actor
 * placement, and item placement outputs. Resolution rejects missing and
 * ambiguous targets and never reads storage, mutates state, or publishes.
 */
final class ReceiptObjectBindingIndex {

  public const SCHEMA_VERSION = 'receipt-object-binding-index-v1';
  public const BASIS = 'receipt_object_binding_index_v1';

  public const TYPE_DISTRICT = 'district';
  public const TYPE_DUNGEON = 'dungeon';
  public const TYPE_ROOM = 'room';
  public const TYPE_ACTOR = 'actor';
  public const TYPE_ITEM = 'item';
  public const TYPE_H14 = 'h14';

  public const TYPES = [
    self::TYPE_DISTRICT,
    self::TYPE_DUNGEON,
    self::TYPE_ROOM,
    self::TYPE_ACTOR,
    self::TYPE_ITEM,
    self::TYPE_H14,
  ];

  private const DUNGEON_ARTIFACT_TYPES = [
    'canonical_dungeon',
    'dungeon',
    'dungeon_version',
  ];

  private const ROOM_ARTIFACT_TYPES = [
    'canonical_room',
    'room',
    'room_version',
  ];

  /**
   * Builds a deterministic binding index from a receipt and optional sources.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or coordinator preview result.
   * @param array<string, mixed> $sources
   *   Optional child/plan sources keyed by preview, h3_anchor_r14,
   *   room_generation, rooms, dungeon, dungeon_receipt, dungeon_plan,
   *   actor_placements, actor_plan, actors, item_placements, item_plan,
   *   item_plans, items, h14, h14_cells, or cells.
   *
   * @return array<string, mixed>
   *   Binding index document.
   */
  public function build(array $receipt, array $sources = []): array {
    $document = $this->receiptDocument($receipt);
    $district_id = $document['district_id'] ?? NULL;
    if (!is_string($district_id) || trim($district_id) === '') {
      throw new \InvalidArgumentException('district_generation_receipt_invalid');
    }
    $district_id = trim($district_id);

    if (!isset($sources['preview']) && isset($receipt['preview']) && is_array($receipt['preview'])) {
      $sources['preview'] = $receipt['preview'];
    }

    $bindings = [];
    foreach (self::TYPES as $type) {
      $bindings[$type] = [];
    }

    $this->bindDistrict($bindings, $document, $district_id);
    $this->bindArtifacts($bindings, $document['child_artifacts'] ?? []);

    $preview = NULL;
    if (isset($sources['preview'])) {
      if (!is_array($sources['preview'])) {
        throw new \InvalidArgumentException('object_binding_preview_source_invalid');
      }
      $preview = isset($sources['preview']['preview']) && is_array($sources['preview']['preview'])
        ? $sources['preview']['preview']
        : $sources['preview'];
    }

    $anchor_cell = NULL;
    if (isset($sources['h3_anchor_r14'])) {
      if (!is_string($sources['h3_anchor_r14']) || trim($sources['h3_anchor_r14']) === '') {
        throw new \InvalidArgumentException('object_binding_h14_source_invalid');
      }
      $anchor_cell = strtolower(trim($sources['h3_anchor_r14']));
    }
    elseif (is_array($preview) && isset($preview['h3_anchor_r14'])) {
      if (!is_string($preview['h3_anchor_r14']) || trim($preview['h3_anchor_r14']) === '') {
        throw new \InvalidArgumentException('object_binding_preview_source_invalid');
      }
      $anchor_cell = strtolower(trim($preview['h3_anchor_r14']));
    }
    if ($anchor_cell !== NULL) {
      $this->bindH14($bindings, $anchor_cell, TRUE, 'district_preview');
    }

    foreach (['dungeon', 'dungeon_receipt', 'dungeon_plan'] as $key) {
      if (array_key_exists($key, $sources)) {
        $this->bindDungeonSource($bindings, $sources[$key], $key);
      }
    }

    foreach (['room_generation', 'rooms'] as $key) {
      if (array_key_exists($key, $sources)) {
        $this->bindRoomSource($bindings, $sources[$key], $key);
      }
    }

    foreach (['actor_placements', 'actor_plan', 'actors'] as $key) {
      if (array_key_exists($key, $sources)) {
        $this->bindActorSource($bindings, $sources[$key], $key);
      }
    }

    foreach (['item_placements', 'item_plan', 'item_plans', 'items'] as $key) {
      if (array_key_exists($key, $sources)) {
        $this->bindItemSource($bindings, $sources[$key], $key);
      }
    }

    foreach (['h14', 'h14_cells', 'cells'] as $key) {
      if (array_key_exists($key, $sources)) {
        $this->bindH14Source($bindings, $sources[$key], $key);
      }
    }

    $counts = [];
    foreach (self::TYPES as $type) {
      foreach ($bindings[$type] as $id => $entries) {
        $entries = array_map(self::normalizeEntry(...), $entries);
        usort($entries, static fn(array $a, array $b): int => self::entrySortKey($a) <=> self::entrySortKey($b));
        $bindings[$type][$id] = $entries;
      }
      ksort($bindings[$type]);
      $counts[$type] = array_sum(array_map('count', $bindings[$type]));
    }

    $index = [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'receipt_id' => isset($document['receipt_id']) && is_string($document['receipt_id']) ? $document['receipt_id'] : NULL,
      'district_id' => $district_id,
      'bindings' => $bindings,
      'counts' => $counts,
      'evidence' => [
        'pure_binding_index' => TRUE,
        'database_mutated' => FALSE,
        'published' => FALSE,
        'model_invoked' => FALSE,
      ],
    ];
    return $index;
  }

  /**
   * Resolves one binding for a type and identifier.
   *
   * @return array<string, mixed>
   *   Binding entry with type, id, kind, source, and details.
   */
  public function resolve(array $index, string $type, string $id): array {
    $type = $this->assertType($type);
    $id = trim($id);
    $entries = $index['bindings'][$type][$id] ?? [];
    if (!is_array($entries) || $entries === []) {
      throw new \DomainException('object_binding_target_missing:' . $type . ':' . $id);
    }
    if (count($entries) > 1) {
      throw new \DomainException('object_binding_target_ambiguous:' . $type . ':' . $id);
    }
    return $entries[0];
  }

  /**
   * Resolves one binding across all types by identifier alone.
   *
   * @return array<string, mixed>
   *   Binding entry with type, id, kind, source, and details.
   */
  public function resolveAny(array $index, string $id): array {
    $id = trim($id);
    $matches = [];
    foreach (self::TYPES as $type) {
      $entries = $index['bindings'][$type][$id] ?? [];
      if (is_array($entries)) {
        foreach ($entries as $entry) {
          $matches[] = $entry;
        }
      }
    }
    if ($matches === []) {
      throw new \DomainException('object_binding_target_missing:*:' . $id);
    }
    if (count($matches) > 1) {
      $types = array_values(array_unique(array_column($matches, 'type')));
      sort($types);
      throw new \DomainException('object_binding_target_ambiguous:*:' . $id . ':' . implode(',', $types));
    }
    return $matches[0];
  }

  /**
   * Reports whether a type/id target exists in the index.
   */
  public function has(array $index, string $type, string $id): bool {
    $type = $this->assertType($type);
    return isset($index['bindings'][$type][trim($id)]);
  }

  /**
   * Returns the receipt document from a wrapper, document, or preview result.
   *
   * @return array<string, mixed>
   *   Receipt document.
   */
  private function receiptDocument(array $receipt): array {
    if (isset($receipt['receipt']) && is_array($receipt['receipt'])) {
      $document = $receipt['receipt'];
    }
    elseif (isset($receipt['district_id']) || isset($receipt['schema_version'])) {
      $document = $receipt;
    }
    else {
      throw new \InvalidArgumentException('district_generation_receipt_invalid');
    }
    if (isset($document['child_artifacts']) && !is_array($document['child_artifacts'])) {
      throw new \InvalidArgumentException('district_generation_receipt_invalid');
    }
    return $document;
  }

  private function bindDistrict(array &$bindings, array $document, string $district_id): void {
    $bindings[self::TYPE_DISTRICT][$district_id][] = [
      'type' => self::TYPE_DISTRICT,
      'id' => $district_id,
      'kind' => 'district',
      'source' => 'district_generation_receipt',
      'details' => [
        'receipt_id' => isset($document['receipt_id']) && is_string($document['receipt_id']) ? $document['receipt_id'] : NULL,
        'world_id' => isset($document['world_id']) && is_string($document['world_id']) ? $document['world_id'] : NULL,
        'level_id' => isset($document['level_id']) && is_int($document['level_id']) ? $document['level_id'] : NULL,
        'profile_id' => isset($document['profile_id']) && is_string($document['profile_id']) ? $document['profile_id'] : NULL,
        'h3_r8' => isset($document['h3_r8']) && is_string($document['h3_r8']) ? strtolower($document['h3_r8']) : NULL,
        'h3_r10' => isset($document['h3_r10']) && is_string($document['h3_r10']) ? strtolower($document['h3_r10']) : NULL,
      ],
    ];
  }

  private function bindArtifacts(array &$bindings, mixed $artifacts): void {
    if (!is_array($artifacts)) {
      throw new \InvalidArgumentException('district_generation_receipt_invalid');
    }
    foreach ($artifacts as $offset => $artifact) {
      if (!is_array($artifact) || !is_string($artifact['artifact_id'] ?? NULL) || trim($artifact['artifact_id']) === ''
        || !is_string($artifact['artifact_type'] ?? NULL)) {
        throw new \InvalidArgumentException('receipt_object_binding_artifact_invalid:' . (string) $offset);
      }
      $artifact_id = trim($artifact['artifact_id']);
      $artifact_type = $artifact['artifact_type'];
      $details = [
        'artifact_type' => $artifact_type,
        'artifact_version' => isset($artifact['artifact_version']) ? (string) $artifact['artifact_version'] : NULL,
        'status' => isset($artifact['status']) && is_string($artifact['status']) ? $artifact['status'] : NULL,
        'uri' => isset($artifact['uri']) && is_string($artifact['uri']) ? $artifact['uri'] : NULL,
        'checksum' => isset($artifact['checksum']) && is_string($artifact['checksum']) ? $artifact['checksum'] : NULL,
      ];
      if (in_array($artifact_type, self::DUNGEON_ARTIFACT_TYPES, TRUE)) {
        $this->addBinding($bindings, self::TYPE_DUNGEON, $artifact_id, 'dungeon_artifact', 'child_artifact', $details);
      }
      elseif (in_array($artifact_type, self::ROOM_ARTIFACT_TYPES, TRUE)) {
        $this->addBinding($bindings, self::TYPE_ROOM, $artifact_id, 'room_artifact', 'child_artifact', $details);
      }
    }
  }

  private function bindDungeonSource(array &$bindings, mixed $source, string $key): void {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    if (array_is_list($source)) {
      foreach ($source as $offset => $item) {
        if (!is_array($item)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        $this->bindDungeonSource($bindings, $item, $key);
      }
      return;
    }
    if (isset($source['room_versions'])) {
      if (!is_array($source['room_versions'])) {
        throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
      }
      foreach ($source['room_versions'] as $offset => $room) {
        if (!is_array($room)) {
          throw new \InvalidArgumentException('object_binding_room_source_invalid:' . (string) $offset);
        }
        $this->addRoomRecord($bindings, $room, $key, 'room');
      }
    }
    $dungeon_id = isset($source['dungeon_id']) && is_string($source['dungeon_id']) && trim($source['dungeon_id']) !== ''
      ? trim($source['dungeon_id'])
      : NULL;
    $draft_id = isset($source['draft_id']) && is_string($source['draft_id']) && trim($source['draft_id']) !== ''
      ? trim($source['draft_id'])
      : NULL;
    $mode = isset($source['mode']) && is_string($source['mode']) ? $source['mode'] : NULL;
    if ($dungeon_id !== NULL) {
      $this->addBinding($bindings, self::TYPE_DUNGEON, $dungeon_id, 'dungeon', $key, [
        'draft_id' => $draft_id,
        'mode' => $mode,
      ]);
    }
    if ($draft_id !== NULL && $draft_id !== $dungeon_id) {
      $this->addBinding($bindings, self::TYPE_DUNGEON, $draft_id, 'dungeon_draft', $key, [
        'dungeon_id' => $dungeon_id,
        'mode' => $mode,
      ]);
    }
  }

  private function bindRoomSource(array &$bindings, mixed $source, string $key): void {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    if (array_is_list($source)) {
      foreach ($source as $offset => $room) {
        if (!is_array($room)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        if (isset($room['room_version']) && is_array($room['room_version'])) {
          $this->addRoomRecord($bindings, $room['room_version'], $key, 'room', $room);
        }
        else {
          $this->addRoomRecord($bindings, $room, $key, 'room');
        }
      }
      return;
    }
    if (isset($source['rooms']) && is_array($source['rooms'])) {
      foreach ($source['rooms'] as $offset => $room) {
        if (!is_array($room)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        $record = isset($room['room_version']) && is_array($room['room_version']) ? $room['room_version'] : $room;
        $this->addRoomRecord($bindings, $record, $key, 'room', $room);
      }
      return;
    }
    $this->addRoomRecord($bindings, $source, $key, 'room');
  }

  private function addRoomRecord(array &$bindings, array $record, string $source, string $kind, array $wrapper = []): void {
    $room_id = $record['room_id'] ?? NULL;
    if (!is_string($room_id) || trim($room_id) === '') {
      throw new \InvalidArgumentException('object_binding_room_record_invalid');
    }
    $room_id = trim($room_id);
    $version_id = $record['room_version_id'] ?? $record['version_id'] ?? NULL;
    $version_id = is_string($version_id) && trim($version_id) !== '' ? trim($version_id) : NULL;
    $selection = is_array($record['selection'] ?? NULL) ? $record['selection'] : [];
    $role = $selection['role'] ?? $wrapper['role'] ?? $record['role'] ?? NULL;
    $index_value = $selection['index'] ?? $wrapper['index'] ?? $record['index'] ?? NULL;
    $details = [
      'version_id' => $version_id,
      'version' => isset($record['version']) && is_scalar($record['version']) ? (string) $record['version'] : NULL,
      'role' => is_string($role) ? $role : NULL,
      'index' => is_int($index_value) ? $index_value : NULL,
      'reused' => isset($record['reused']) && is_bool($record['reused']) ? $record['reused'] : NULL,
      'generated' => isset($record['generated']) && is_bool($record['generated']) ? $record['generated'] : NULL,
    ];
    $this->addBinding($bindings, self::TYPE_ROOM, $room_id, $kind, $source, $details);
    if ($version_id !== NULL && $version_id !== $room_id) {
      $this->addBinding($bindings, self::TYPE_ROOM, $version_id, 'room_version', $source, [
        'room_id' => $room_id,
      ] + $details);
    }
  }

  private function bindActorSource(array &$bindings, mixed $source, string $key): void {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    if (array_is_list($source)) {
      foreach ($source as $offset => $placement) {
        if (!is_array($placement)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        if (isset($placement['placements']) && is_array($placement['placements'])) {
          $this->bindActorSource($bindings, $placement, $key);
        }
        else {
          $this->addActorPlacement($bindings, $placement, $key, $offset);
        }
      }
      return;
    }
    if (!isset($source['placements'])) {
      if (isset($source['instance_key'])) {
        $this->addActorPlacement($bindings, $source, $key, 0);
        return;
      }
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    if (!is_array($source['placements'])) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    foreach ($source['placements'] as $offset => $placement) {
      if (!is_array($placement)) {
        throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
      }
      $this->addActorPlacement($bindings, $placement, $key, $offset);
    }
  }

  private function addActorPlacement(array &$bindings, array $placement, string $source, int|string $offset): void {
    $instance_key = $placement['instance_key'] ?? NULL;
    if (!is_string($instance_key) || trim($instance_key) === '') {
      throw new \InvalidArgumentException('object_binding_actor_invalid:' . (string) $offset);
    }
    $instance_key = trim($instance_key);
    $actor_id = isset($placement['actor_id']) && is_string($placement['actor_id']) && trim($placement['actor_id']) !== ''
      ? trim($placement['actor_id'])
      : NULL;
    $h3_index = isset($placement['h3_index']) && is_string($placement['h3_index']) && trim($placement['h3_index']) !== ''
      ? strtolower(trim($placement['h3_index']))
      : NULL;
    $details = [
      'actor_id' => $actor_id,
      'version' => isset($placement['version']) && is_scalar($placement['version']) ? (string) $placement['version'] : NULL,
      'level' => isset($placement['level']) && is_int($placement['level']) ? $placement['level'] : NULL,
      'h3_index' => $h3_index,
    ];
    $this->addBinding($bindings, self::TYPE_ACTOR, $instance_key, 'actor_placement', $source, $details);
    if ($actor_id !== NULL && $actor_id !== $instance_key) {
      $this->addBinding($bindings, self::TYPE_ACTOR, $actor_id, 'actor_definition', $source, [
        'instance_key' => $instance_key,
      ] + $details);
    }
    if ($h3_index !== NULL) {
      $this->bindH14($bindings, $h3_index, FALSE, $source, self::TYPE_ACTOR, $instance_key);
    }
  }

  private function bindItemSource(array &$bindings, mixed $source, string $key): void {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    if (isset($source['placements']) && is_array($source['placements'])) {
      foreach ($source['placements'] as $offset => $placement) {
        if (!is_array($placement)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        $this->addItemPlacement($bindings, $placement, $key, $offset);
      }
      return;
    }
    if (array_is_list($source)) {
      foreach ($source as $offset => $item) {
        if (!is_array($item)) {
          throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
        }
        if (isset($item['placements']) && is_array($item['placements'])) {
          $this->bindItemSource($bindings, $item, $key);
        }
        else {
          $this->addItemPlacement($bindings, $item, $key, $offset);
        }
      }
      return;
    }
    if (isset($source['instance_id'])) {
      $this->addItemPlacement($bindings, $source, $key, 0);
      return;
    }
    throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
  }

  private function addItemPlacement(array &$bindings, array $placement, string $source, int|string $offset): void {
    $instance_id = $placement['instance_id'] ?? NULL;
    if (!is_string($instance_id) || trim($instance_id) === '') {
      throw new \InvalidArgumentException('object_binding_item_invalid:' . (string) $offset);
    }
    $instance_id = trim($instance_id);
    $definition_ref = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
    $definition_id = $placement['definition_id'] ?? $definition_ref['definition_id'] ?? NULL;
    $definition_id = is_string($definition_id) && trim($definition_id) !== '' ? trim($definition_id) : NULL;
    $version = $placement['version'] ?? $definition_ref['version'] ?? NULL;
    $h14 = $placement['h3_index_res14'] ?? $placement['h3_index'] ?? NULL;
    $h14 = is_string($h14) && trim($h14) !== '' ? strtolower(trim($h14)) : NULL;
    $anchor_hex = $placement['anchor_hex'] ?? NULL;
    if (is_array($anchor_hex)) {
      $anchor_hex = [
        'q' => isset($anchor_hex['q']) && is_int($anchor_hex['q']) ? $anchor_hex['q'] : NULL,
        'r' => isset($anchor_hex['r']) && is_int($anchor_hex['r']) ? $anchor_hex['r'] : NULL,
      ];
    }
    else {
      $anchor_hex = NULL;
    }
    $details = [
      'definition_id' => $definition_id,
      'version' => is_scalar($version) ? (string) $version : NULL,
      'room_id' => isset($placement['room_id']) && is_string($placement['room_id']) ? $placement['room_id'] : NULL,
      'anchor_hex' => $anchor_hex,
      'h3_index_res14' => $h14,
      'status' => isset($placement['status']) && is_string($placement['status']) ? $placement['status'] : NULL,
      'source_receipt' => isset($placement['source_receipt']) && is_string($placement['source_receipt']) ? $placement['source_receipt'] : NULL,
    ];
    $this->addBinding($bindings, self::TYPE_ITEM, $instance_id, 'item_placement', $source, $details);
    if ($definition_id !== NULL && $definition_id !== $instance_id) {
      $this->addBinding($bindings, self::TYPE_ITEM, $definition_id, 'item_definition', $source, [
        'instance_id' => $instance_id,
      ] + $details);
    }
    if ($h14 !== NULL) {
      $this->bindH14($bindings, $h14, FALSE, $source, self::TYPE_ITEM, $instance_id);
    }
  }

  private function bindH14Source(array &$bindings, mixed $source, string $key): void {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid');
    }
    foreach ($source as $offset => $cell) {
      if (is_string($cell)) {
        $index = strtolower(trim($cell));
        if ($index === '') {
          throw new \InvalidArgumentException('object_binding_h14_invalid:' . (string) $offset);
        }
        $this->bindH14($bindings, $index, TRUE, $key);
        continue;
      }
      if (!is_array($cell)) {
        throw new \InvalidArgumentException('object_binding_' . $key . '_source_invalid:' . (string) $offset);
      }
      $index = $cell['h3_index_r14'] ?? $cell['h3_index_res14'] ?? $cell['h3_index'] ?? $cell['h14'] ?? NULL;
      if (!is_string($index) || trim($index) === '') {
        throw new \InvalidArgumentException('object_binding_h14_invalid:' . (string) $offset);
      }
      $occupant_type = isset($cell['occupant_type']) && is_string($cell['occupant_type']) ? $cell['occupant_type'] : NULL;
      $occupant_id = isset($cell['occupant_id']) && is_string($cell['occupant_id']) ? $cell['occupant_id'] : NULL;
      $this->bindH14($bindings, strtolower(trim($index)), TRUE, $key, $occupant_type, $occupant_id);
    }
  }

  private function bindH14(array &$bindings, string $cell, bool $anchor, string $source, ?string $occupant_type = NULL, ?string $occupant_id = NULL): void {
    if (!isset($bindings[self::TYPE_H14][$cell])) {
      $bindings[self::TYPE_H14][$cell] = [[
        'type' => self::TYPE_H14,
        'id' => $cell,
        'kind' => 'h14_cell',
        'source' => $source,
        'details' => [
          'sources' => [],
          'anchor' => FALSE,
          'occupants' => [],
        ],
      ]];
    }
    $entry = &$bindings[self::TYPE_H14][$cell][0];
    $entry['details']['anchor'] = $entry['details']['anchor'] || $anchor;
    if (!in_array($source, $entry['details']['sources'], TRUE)) {
      $entry['details']['sources'][] = $source;
    }
    if ($occupant_type !== NULL && $occupant_id !== NULL) {
      $occupant = ['type' => $occupant_type, 'id' => $occupant_id];
      if (!in_array($occupant, $entry['details']['occupants'], TRUE)) {
        $entry['details']['occupants'][] = $occupant;
      }
    }
    unset($entry);
  }

  private function addBinding(array &$bindings, string $type, string $id, string $kind, string $source, array $details): void {
    if ($id === '') {
      throw new \InvalidArgumentException('object_binding_id_invalid');
    }
    $bindings[$type][$id][] = [
      'type' => $type,
      'id' => $id,
      'kind' => $kind,
      'source' => $source,
      'details' => $details,
    ];
  }

  private function assertType(string $type): string {
    $type = strtolower(trim($type));
    if (!in_array($type, self::TYPES, TRUE)) {
      throw new \InvalidArgumentException('object_binding_type_invalid:' . $type);
    }
    return $type;
  }

  /**
   * Normalizes H14 detail lists into deterministic order.
   */
  private static function normalizeEntry(array $entry): array {
    if (!is_array($entry['details'] ?? NULL)) {
      $entry['details'] = [];
    }
    if (isset($entry['details']['sources']) && is_array($entry['details']['sources'])) {
      $entry['details']['sources'] = array_values(array_unique($entry['details']['sources']));
      sort($entry['details']['sources']);
    }
    if (isset($entry['details']['occupants']) && is_array($entry['details']['occupants'])) {
      usort($entry['details']['occupants'], static fn(array $a, array $b): int => [$a['type'] ?? '', $a['id'] ?? ''] <=> [$b['type'] ?? '', $b['id'] ?? '']);
    }
    return $entry;
  }

  /**
   * Canonical sort key for deterministic entry ordering.
   */
  private static function entrySortKey(array $entry): string {
    return json_encode([
      $entry['kind'] ?? '',
      $entry['source'] ?? '',
      is_array($entry['details'] ?? NULL) ? $entry['details'] : [],
    ], JSON_THROW_ON_ERROR);
  }

}
