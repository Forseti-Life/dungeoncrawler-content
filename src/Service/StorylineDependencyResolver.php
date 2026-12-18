<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves a storyline's latest published transitive dependencies.
 */
final class StorylineDependencyResolver {

  public function __construct(private readonly ?StorylinePublicationStorage $publications = NULL) {}

  private function publications(): StorylinePublicationStorage {
    return $this->publications ?? throw new \LogicException('storyline_dependency_publications_unavailable');
  }

  /**
   * Prevents treating dependent storylines as standalone before composition.
   */
  public static function assertCompositionAvailable(string $template_id, array $definition): void {
    $metadata = array_key_exists('metadata', $definition) ? $definition['metadata'] : [];
    if (!is_array($metadata)) {
      throw new \UnexpectedValueException('storyline_dependency_metadata_invalid:' . $template_id);
    }
    if (!array_key_exists('storyline_dependencies', $metadata)) {
      return;
    }
    $dependencies = $metadata['storyline_dependencies'];
    if (!is_array($dependencies) || !array_is_list($dependencies)) {
      throw new \UnexpectedValueException('storyline_dependency_list_invalid:' . $template_id);
    }
    if ($dependencies !== []) {
      throw new \DomainException('storyline_dependency_composition_not_ready:' . $template_id);
    }
  }

  /**
   * Returns dependencies in owner-before-dependent order.
   *
   * The root may be an unpublished draft projection. Dependencies are resolved
   * from their pinned publication or version, or the latest publication when
   * neither is pinned. Shared transitive pins must agree.
   */
  public function resolve(string $template_id, array $definition): array {
    if ($template_id === '' || trim($template_id) !== $template_id || ($definition['template_id'] ?? NULL) !== $template_id) {
      throw new \InvalidArgumentException('storyline_dependency_root_identity_invalid:' . $template_id);
    }
    $visited = [];
    $pins = [];
    $active = [$template_id => TRUE];
    $resolved = [];
    $visit = function (array $node, string $owner) use (&$visit, &$visited, &$pins, &$active, &$resolved): void {
      $metadata = array_key_exists('metadata', $node) ? $node['metadata'] : [];
      if (!is_array($metadata)) {
        throw new \UnexpectedValueException('storyline_dependency_metadata_invalid:' . $owner);
      }
      $dependencies = array_key_exists('storyline_dependencies', $metadata) ? $metadata['storyline_dependencies'] : [];
      if (!is_array($dependencies) || !array_is_list($dependencies)) {
        throw new \UnexpectedValueException('storyline_dependency_list_invalid:' . $owner);
      }
      $direct = [];
      foreach ($dependencies as $dependency) {
        if (!is_array($dependency)
          || !is_string($dependency['template_id'] ?? NULL)
          || trim($dependency['template_id']) !== $dependency['template_id']
          || $dependency['template_id'] === '') {
          throw new \UnexpectedValueException('storyline_dependency_reference_invalid:' . $owner);
        }
        $id = $dependency['template_id'];
        if (isset($direct[$id])) {
          throw new \UnexpectedValueException('storyline_dependency_duplicate:' . $owner . ':' . $id);
        }
        $direct[$id] = TRUE;
        if (isset($active[$id])) {
          throw new \UnexpectedValueException('storyline_dependency_cycle:' . $owner . ':' . $id);
        }
        $publication_id = $dependency['publication_id'] ?? NULL;
        $version = $dependency['version'] ?? NULL;
        if ($publication_id !== NULL && (!is_string($publication_id) || preg_match('/^[a-f0-9]{64}$/', $publication_id) !== 1)) {
          throw new \UnexpectedValueException('storyline_dependency_reference_invalid:' . $owner . ':' . $id);
        }
        if ($version !== NULL && (!is_string($version) || trim($version) === '')) {
          throw new \UnexpectedValueException('storyline_dependency_reference_invalid:' . $owner . ':' . $id);
        }
        if (isset($visited[$id])) {
          if ($publication_id !== NULL && $pins[$id] !== $publication_id) {
            throw new \UnexpectedValueException('storyline_dependency_version_conflict:' . $id);
          }
          continue;
        }
        if ($publication_id !== NULL) {
          $publication = $this->publications()->load($id, $publication_id);
          if (!$publication['is_publication']) {
            throw new \UnexpectedValueException('storyline_dependency_publication_unverified:' . $id . ':' . $publication_id);
          }
          if ($version !== NULL) {
            $actual = $publication['template_data']['metadata']['version'] ?? $publication['template_data']['version'] ?? NULL;
            if ($actual !== $version) {
              throw new \UnexpectedValueException('storyline_dependency_version_conflict:' . $id);
            }
          }
        }
        elseif ($version !== NULL) {
          $publication = $this->publications()->loadVersion($id, $version);
        }
        else {
          $publication = $this->publications()->loadLatestVerified($id);
        }
        $visited[$id] = TRUE;
        $pins[$id] = $publication['publication_id'];
        $active[$id] = TRUE;
        $visit($publication['template_data'], $id);
        unset($active[$id]);
        $resolved[] = $publication;
      }
    };
    $visit($definition, $template_id);
    return $resolved;
  }

  /**
   * Builds a typed dependency graph across storyline draft objects.
   */
  public function dependencyGraph(array $draft): array {
    $nodes = [];
    $edges = [];
    $findings = [];
    $edge_keys = [];
    $finding_keys = [];
    $cycles = [];

    $add_node = static function (string $type, string $id) use (&$nodes): void {
      if ($id === '' || trim($id) !== $id) {
        return;
      }
      $nodes[$type . ':' . $id] = ['type' => $type, 'id' => $id, 'key' => $type . ':' . $id];
    };
    $entries = static function (mixed $value): array {
      $result = [];
      if (!is_array($value)) {
        return $result;
      }
      foreach ($value as $key => $entry) {
        if (is_array($entry)) {
          $result[] = [is_string($key) ? $key : NULL, $entry];
        }
      }
      return $result;
    };
    $values = static function (mixed $value): array {
      if (!is_array($value)) {
        return [];
      }
      return array_values(array_filter($value, static fn(mixed $item): bool => is_string($item) && $item !== ''));
    };
    $id_of = static function (array $row, array $fields, ?string $fallback = NULL): ?string {
      foreach ($fields as $field) {
        if (is_string($row[$field] ?? NULL) && $row[$field] !== '') {
          return $row[$field];
        }
      }
      return is_string($fallback) && $fallback !== '' ? $fallback : NULL;
    };
    $add_finding = static function (array $finding) use (&$findings, &$finding_keys): void {
      $key = implode('|', [
        (string) ($finding['code'] ?? ''),
        (string) ($finding['path'] ?? ''),
        (string) ($finding['target_id'] ?? ''),
        (string) ($finding['relation'] ?? ''),
        (string) ($finding['expected'] ?? ''),
        (string) ($finding['actual'] ?? ''),
      ]);
      if (isset($finding_keys[$key])) {
        return;
      }
      $finding_keys[$key] = TRUE;
      $findings[] = $finding;
    };
    $add_edge = static function (
      string $from_type,
      string $from_id,
      string $relation,
      ?string $target_type,
      ?string $target_id,
      string $path
    ) use (&$nodes, &$edges, &$edge_keys, $add_finding): void {
      if ($from_id === '' || $target_id === NULL || $target_id === '') {
        return;
      }
      if ($target_type === NULL) {
        foreach (['actor', 'institution', 'room', 'district', 'item', 'chapter', 'scene', 'task', 'objective'] as $candidate) {
          if (isset($nodes[$candidate . ':' . $target_id])) {
            $target_type = $candidate;
            break;
          }
        }
        $target_type = $target_type ?? 'unknown';
      }
      $key = implode('|', [$from_type, $from_id, $relation, $target_type, $target_id, $path]);
      if (isset($edge_keys[$key])) {
        $add_finding([
          'code' => 'graph_duplicate_edge',
          'object_type' => $from_type,
          'object_id' => $from_id,
          'relation' => $relation,
          'path' => $path,
          'target_id' => $target_id,
          'detail' => 'Duplicate dependency edge.',
        ]);
        return;
      }
      $edge_keys[$key] = TRUE;
      $resolved = isset($nodes[$target_type . ':' . $target_id]);
      $edges[] = [
        'from_type' => $from_type,
        'from_id' => $from_id,
        'to_type' => $target_type,
        'to_id' => $target_id,
        'relation' => $relation,
        'path' => $path,
        'resolved' => $resolved,
      ];
      if (!$resolved) {
        $add_finding([
          'code' => 'graph_dangling_reference',
          'object_type' => $from_type,
          'object_id' => $from_id,
          'relation' => $relation,
          'path' => $path,
          'target_id' => $target_id,
          'target_type' => $target_type,
          'detail' => 'Dependency reference target does not exist.',
        ]);
      }
    };

    $objects = is_array($draft['objects'] ?? NULL) ? $draft['objects'] : [];
    $flow = is_array($draft['process_flow'] ?? NULL) ? $draft['process_flow'] : [];

    $actor_rows = $entries($objects['actors']['generation_specs'] ?? []);
    $institution_value = $objects['institutions'] ?? ($draft['metadata']['storyline_builder']['institutions'] ?? []);
    $institution_rows = $entries($institution_value);
    $room_rows = $entries($objects['rooms']['generation_specs'] ?? []);
    $dungeon_rows = $entries($objects['dungeons']['generation_specs'] ?? []);
    $item_rows = $entries($objects['items']['generation_specs'] ?? []);
    $chapter_rows = $entries($flow['chapters'] ?? []);
    $scene_rows = $entries($flow['scenes'] ?? []);
    $task_rows = $entries($flow['tasks'] ?? ($draft['metadata']['storyline_builder']['objectives'] ?? []));
    $objective_rows = $entries($flow['objectives'] ?? []);

    foreach ($actor_rows as [$key, $row]) {
      $id = $id_of($row, ['actor_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('actor', $id);
      }
    }
    foreach ($institution_rows as [$key, $row]) {
      $id = $id_of($row, ['institution_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('institution', $id);
      }
    }
    foreach ($room_rows as [$key, $row]) {
      $id = $id_of($row, ['room_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('room', $id);
      }
    }
    foreach ($dungeon_rows as [$key, $row]) {
      $id = $id_of($row, ['dungeon_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('district', $id);
      }
    }
    foreach ($item_rows as [$key, $row]) {
      $id = $id_of($row, ['item_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('item', $id);
      }
    }
    foreach ($chapter_rows as [$key, $row]) {
      $id = $id_of($row, ['chapter_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('chapter', $id);
      }
    }
    foreach ($scene_rows as [$key, $row]) {
      $id = $id_of($row, ['scene_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('scene', $id);
      }
    }
    foreach ($task_rows as [$key, $row]) {
      $id = $id_of($row, ['task_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('task', $id);
      }
    }
    foreach ($objective_rows as [$key, $row]) {
      $id = $id_of($row, ['objective_id', 'id'], $key);
      if ($id !== NULL) {
        $add_node('objective', $id);
      }
    }

    foreach ($actor_rows as [$key, $row]) {
      $id = $id_of($row, ['actor_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'objects.actors.generation_specs.' . $id;
      $add_edge('actor', $id, 'chapter', 'chapter', is_string($row['chapter_id'] ?? NULL) ? $row['chapter_id'] : NULL, $base . '.chapter_id');
      $add_edge('actor', $id, 'scene', 'scene', is_string($row['scene_id'] ?? NULL) ? $row['scene_id'] : NULL, $base . '.scene_id');
      $add_edge('actor', $id, 'location', 'room', is_string($row['location_id'] ?? NULL) ? $row['location_id'] : NULL, $base . '.location_id');
      foreach ($entries($row['affiliations'] ?? []) as [, $affiliation]) {
        $add_edge(
          'actor',
          $id,
          'affiliation',
          'institution',
          is_string($affiliation['institution_id'] ?? NULL) ? $affiliation['institution_id'] : NULL,
          $base . '.affiliations'
        );
      }
    }

    foreach ($entries($objects['actors']['relationships'] ?? []) as [, $relationship]) {
      $from = is_string($relationship['source_actor_id'] ?? NULL) ? $relationship['source_actor_id'] : NULL;
      $to = is_string($relationship['target_actor_id'] ?? NULL) ? $relationship['target_actor_id'] : NULL;
      if ($from !== NULL) {
        $add_edge('actor', $from, 'relationship', 'actor', $to, 'objects.actors.relationships.' . $from);
      }
    }

    foreach ($institution_rows as [$key, $row]) {
      $id = $id_of($row, ['institution_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'objects.institutions.' . $id;
      $add_edge('institution', $id, 'parent_institution', 'institution', is_string($row['parent_institution_id'] ?? NULL) ? $row['parent_institution_id'] : NULL, $base . '.parent_institution_id');
      $add_edge('institution', $id, 'leader', 'actor', is_string($row['leader_actor_id'] ?? NULL) ? $row['leader_actor_id'] : NULL, $base . '.leader_actor_id');
      $add_edge('institution', $id, 'seat', 'room', is_string($row['seat_id'] ?? NULL) ? $row['seat_id'] : NULL, $base . '.seat_id');
      foreach ($entries($row['stances'] ?? []) as [$stance_key, $stance]) {
        $target = is_string($stance['toward_institution_id'] ?? NULL) ? $stance['toward_institution_id'] : NULL;
        $stance_path = $base . '.stances' . ($stance_key === NULL ? '' : '.' . $stance_key);
        $add_edge('institution', $id, 'stance', 'institution', $target, $stance_path);
        if ($target !== NULL && $target === $id) {
          $add_finding([
            'code' => 'graph_self_stance',
            'object_type' => 'institution',
            'object_id' => $id,
            'relation' => 'stance',
            'path' => $stance_path . '.toward_institution_id',
            'target_id' => $target,
            'detail' => 'Institution cannot hold a stance toward itself.',
          ]);
        }
      }
    }

    $room_dungeon = [];
    foreach ($room_rows as [$key, $row]) {
      $id = $id_of($row, ['room_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'objects.rooms.generation_specs.' . $id;
      $dungeon_id = is_string($row['dungeon_id'] ?? NULL) ? $row['dungeon_id'] : NULL;
      if ($dungeon_id !== NULL) {
        $room_dungeon[$id] = $dungeon_id;
      }
      $add_edge('room', $id, 'dungeon', 'district', $dungeon_id, $base . '.dungeon_id');
      $add_edge('room', $id, 'chapter', 'chapter', is_string($row['chapter_id'] ?? NULL) ? $row['chapter_id'] : NULL, $base . '.chapter_id');
      $add_edge('room', $id, 'scene', 'scene', is_string($row['scene_id'] ?? NULL) ? $row['scene_id'] : NULL, $base . '.scene_id');
    }

    foreach ($dungeon_rows as [$key, $row]) {
      $id = $id_of($row, ['dungeon_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'objects.dungeons.generation_specs.' . $id;
      $add_edge('district', $id, 'chapter', 'chapter', is_string($row['chapter_id'] ?? NULL) ? $row['chapter_id'] : NULL, $base . '.chapter_id');
      $entrance = is_string($row['entrance_room'] ?? NULL)
        ? $row['entrance_room']
        : (is_string($row['entrance_room_id'] ?? NULL) ? $row['entrance_room_id'] : NULL);
      if ($entrance !== NULL) {
        $add_edge('district', $id, 'entrance_room', 'room', $entrance, $base . '.entrance_room');
        if (isset($room_dungeon[$entrance]) && $room_dungeon[$entrance] !== $id) {
          $add_finding([
            'code' => 'graph_inverse_mismatch',
            'object_type' => 'room',
            'object_id' => $entrance,
            'relation' => 'dungeon_id',
            'path' => 'objects.rooms.generation_specs.' . $entrance . '.dungeon_id',
            'target_id' => $id,
            'expected' => $id,
            'actual' => $room_dungeon[$entrance],
            'detail' => 'Room dungeon back-reference does not match the owning district.',
          ]);
        }
      }
    }

    foreach ($scene_rows as [$key, $row]) {
      $id = $id_of($row, ['scene_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'process_flow.scenes.' . $id;
      $add_edge('scene', $id, 'chapter', 'chapter', is_string($row['chapter_id'] ?? NULL) ? $row['chapter_id'] : NULL, $base . '.chapter_id');
      foreach ($values($row['room_ids'] ?? []) as $room_id) {
        $add_edge('scene', $id, 'scene_room', 'room', $room_id, $base . '.room_ids');
      }
      foreach ($values($row['character_ids'] ?? []) as $actor_id) {
        $add_edge('scene', $id, 'scene_character', 'actor', $actor_id, $base . '.character_ids');
      }
      $add_edge('scene', $id, 'location', 'room', is_string($row['location_id'] ?? NULL) ? $row['location_id'] : NULL, $base . '.location_id');
    }

    foreach ($task_rows as [$key, $row]) {
      $id = $id_of($row, ['task_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'process_flow.tasks.' . $id;
      $add_edge('task', $id, 'chapter', 'chapter', is_string($row['chapter_id'] ?? NULL) ? $row['chapter_id'] : NULL, $base . '.chapter_id');
      $add_edge('task', $id, 'scene', 'scene', is_string($row['scene_id'] ?? NULL) ? $row['scene_id'] : NULL, $base . '.scene_id');
      foreach ($values($row['unlocks_after'] ?? []) as $required) {
        $add_edge('task', $id, 'unlocks_after', 'task', $required, $base . '.unlocks_after');
      }
      $add_edge('task', $id, 'location', 'room', is_string($row['location_id'] ?? NULL) ? $row['location_id'] : NULL, $base . '.location_id');
    }

    foreach ($objective_rows as [$key, $row]) {
      $id = $id_of($row, ['objective_id', 'id'], $key);
      if ($id === NULL) {
        continue;
      }
      $base = 'process_flow.objectives.' . $id;
      $add_edge('objective', $id, 'task', 'task', is_string($row['task_id'] ?? NULL) ? $row['task_id'] : NULL, $base . '.task_id');
      $add_edge('objective', $id, 'location', 'room', is_string($row['location_id'] ?? NULL) ? $row['location_id'] : NULL, $base . '.location_id');
      $typed_targets = [
        'target_actor_id' => ['actor', 'target_actor'],
        'target_item_id' => ['item', 'target_item'],
        'target_institution_id' => ['institution', 'target_institution'],
        'target_room_id' => ['room', 'target_room'],
      ];
      foreach ($typed_targets as $field => [$target_type, $relation]) {
        if (is_string($row[$field] ?? NULL)) {
          $add_edge('objective', $id, $relation, $target_type, $row[$field], $base . '.' . $field);
        }
      }
    }

    $parent = [];
    foreach ($edges as $edge) {
      if ($edge['relation'] === 'parent_institution' && $edge['from_type'] === 'institution') {
        $parent[$edge['from_id']] = $edge['to_id'];
      }
    }
    $done = [];
    foreach (array_keys($parent) as $start) {
      if (isset($done[$start])) {
        continue;
      }
      $path = [];
      $positions = [];
      $current = $start;
      $terminal = [];
      while (is_string($current) && isset($parent[$current])) {
        if (isset($positions[$current])) {
          $cycle = array_slice($path, $positions[$current]);
          $signature = $cycle;
          sort($signature);
          $signature_key = implode('|', array_unique($signature));
          $existing = array_filter($cycles, static function (array $item) use ($signature_key): bool {
            $ids = array_column($item, 'institution_id');
            sort($ids);
            return implode('|', array_unique($ids)) === $signature_key;
          });
          if ($existing === []) {
            $cycle_nodes = array_map(static fn(string $institution_id): array => [
              'type' => 'institution',
              'institution_id' => $institution_id,
            ], $cycle);
            $cycles[] = $cycle_nodes;
            $add_finding([
              'code' => 'graph_parent_cycle',
              'object_type' => 'institution',
              'object_id' => $cycle[0],
              'relation' => 'parent_institution',
              'path' => 'objects.institutions.' . $cycle[0] . '.parent_institution_id',
              'target_id' => $cycle[count($cycle) > 1 ? 1 : 0],
              'detail' => 'Institution parent hierarchy contains a cycle.',
            ]);
          }
          break;
        }
        $positions[$current] = count($path);
        $path[] = $current;
        $current = $parent[$current];
        if (isset($done[$current])) {
          break;
        }
      }
      foreach ($path as $visited) {
        $done[$visited] = TRUE;
      }
    }

    $unresolved = count(array_filter($edges, static fn(array $edge): bool => !$edge['resolved']));
    return [
      'nodes' => array_values($nodes),
      'edges' => array_values($edges),
      'findings' => array_values($findings),
      'cycles' => $cycles,
      'summary' => [
        'nodes' => count($nodes),
        'edges' => count($edges),
        'unresolved_edges' => $unresolved,
        'findings' => count($findings),
        'cycles' => count($cycles),
      ],
    ];
  }

}
