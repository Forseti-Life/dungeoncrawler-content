<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Compares directly referenced identities without assigning ownership.
 */
final class StorylineSharedObjectInspector {

  public function __construct(private readonly StorylineRealizationService $realization) {}

  public function compare(array $left, array $right): array {
    $left_id = (string) ($left['template_id'] ?? '');
    $right_id = (string) ($right['template_id'] ?? '');
    if ($left_id === '' || $right_id === '' || $left_id === $right_id) {
      throw new \InvalidArgumentException('storyline_shared_object_distinct_storylines_required');
    }
    $left_objects = $this->identities($left);
    $right_objects = $this->identities($right);
    $shared = [];
    foreach ($left_objects as $family => $ids) {
      foreach (array_intersect_key($ids, $right_objects[$family] ?? []) as $id => $_) {
        $shared[] = ['family' => $family, 'id' => (string) $id];
      }
    }
    usort($shared, static fn(array $a, array $b): int => [$a['family'], $a['id']] <=> [$b['family'], $b['id']]);
    return [
      'storyline_id' => $left_id,
      'other_storyline_id' => $right_id,
      'shared_objects' => $shared,
      'scope' => 'direct_references_only',
      'complete' => FALSE,
      'note' => 'This comparison does not inspect objects inside sites, establish ownership, select published versions, or create a dependency.',
    ];
  }

  private function identities(array $definition): array {
    $identities = $this->realization->describeStorylineReferenceIdentities($definition);
    $manifest = $this->realization->describeStorylineAssets(['template_data' => $definition]);
    foreach ([
      'dungeon' => ['dungeons', 'dungeon_id'],
      'room' => ['rooms', 'room_id'],
      'actor' => ['actors', 'entity_ref'],
      'item' => ['items', 'content_id'],
      'quest' => ['quests', 'quest_id'],
      'location' => ['locations', 'location_id'],
    ] as $family => [$collection, $field]) {
      foreach ($manifest[$collection] as $entry) {
        $id = (string) ($entry[$field] ?? '');
        if ($id === '') {
          throw new \UnexpectedValueException('storyline_shared_object_identity_missing:' . $family);
        }
        $identities[$family][$id] = TRUE;
      }
    }
    foreach ($definition['metadata']['storyline_builder']['institutions'] ?? [] as $institution) {
      if (!is_array($institution) || !is_string($institution['institution_id'] ?? NULL) || $institution['institution_id'] === '') {
        throw new \UnexpectedValueException('storyline_shared_object_identity_missing:institution');
      }
      $identities['institution'][$institution['institution_id']] = TRUE;
    }
    return $identities;
  }

}
