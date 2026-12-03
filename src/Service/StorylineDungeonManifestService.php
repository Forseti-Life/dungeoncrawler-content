<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;

/**
 * Describes the immutable dungeon portion of a storyline object manifest.
 *
 * This is not a complete storyline manifest: direct actors, items, quests,
 * institutions, and other non-room references require their own authorities.
 */
final class StorylineDungeonManifestService {

  public function __construct(
    private readonly RuntimeCanonicalContentResolver $resolver,
    private readonly DungeonConnectorSnapshotStorage $connectors,
  ) {}

  /**
   * Builds exact dungeon, room, connector, and placed-definition pins.
   */
  public function describe(string $dungeon_id, string $version_id): array {
    $published = $this->resolver->resolvePinnedPublishedDungeonSource([
      'dungeon_id' => $dungeon_id,
      'version_id' => $version_id,
    ]);
    $connector_rows = $this->connectors->load($dungeon_id, $version_id);
    $rooms = [];
    $definitions = [];
    $implicit_actor_quests = [];
    $snapshot_actor_quests = [];
    $item_quest_associations = [];
    foreach ($published['aggregate']['room_placements'] as $placement) {
      $placement_id = (string) $placement['placement_id'];
      $version = $published['room_versions_by_placement'][$placement_id] ?? NULL;
      if (!is_array($version) || !is_array($version['row'] ?? NULL) || !is_array($version['room'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_dungeon_manifest_room_missing:' . $placement_id);
      }
      if ((int) ($version['row']['published_at'] ?? 0) <= 0
        || preg_match('/^[a-f0-9]{64}$/', (string) ($version['row']['payload_hash'] ?? '')) !== 1) {
        throw new \UnexpectedValueException('storyline_dungeon_manifest_room_unpublished:' . $placement_id);
      }
      $rooms[$placement_id] = [
        'room_id' => (string) $placement['room_id'],
        'version_id' => (string) $placement['version_id'],
        'payload_hash' => (string) $version['row']['payload_hash'],
      ];
      $entities = $version['room']['placements'] ?? [];
      if (!is_array($entities) || !array_is_list($entities)) {
        throw new \UnexpectedValueException('storyline_dungeon_manifest_placements_invalid:' . $placement_id);
      }
      foreach ($entities as $entity) {
        if (!is_array($entity) || !is_array($entity['definition_ref'] ?? NULL) || !is_array($entity['definition_snapshot'] ?? NULL)) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_definition_missing:' . $placement_id);
        }
        $reference = $entity['definition_ref'];
        $family = (string) ($reference['family'] ?? '');
        $id = (string) ($reference['definition_id'] ?? '');
        $definition_version = (string) ($reference['version'] ?? '');
        if (!in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)
          || $id === ''
          || !CanonicalDefinitionService::placementSnapshotMatches($entity['definition_snapshot'], $family, $id, $definition_version)) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_definition_invalid:' . $placement_id . ':' . $family . ':' . $id);
        }
        $pin = [
          'family' => $family,
          'definition_id' => $id,
          'version' => $definition_version,
          'snapshot_hash' => $this->hash($entity['definition_snapshot']),
        ];
        if (isset($definitions[$family][$id]) && $definitions[$family][$id] !== $pin) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_definition_conflict:' . $family . ':' . $id);
        }
        $definitions[$family][$id] = $pin;
        if ($family === 'item') {
          $association = CanonicalRoomProjectionService::describeItemQuestAssociation($entity['definition_snapshot']['payload']);
          if ($association !== NULL && $association !== '') {
            $item_quest_associations[] = [
              'room_placement_id' => $placement_id,
              'item_instance_id' => (string) ($entity['instance_id'] ?? ''),
              'item_id' => $id,
              'quest_id' => $association,
            ];
          }
        }
        if ($family !== 'actor' && array_key_exists('actor_quest_defaults_snapshot', $entity)) {
          throw new \UnexpectedValueException('room_actor_quest_defaults_family_invalid:' . $id);
        }
        if ($family === 'actor') {
          $actor_quests = [
            'room_placement_id' => $placement_id,
            'actor_instance_id' => (string) ($entity['instance_id'] ?? ''),
            'actor_id' => $id,
          ];
          if (array_key_exists('actor_quest_defaults_snapshot', $entity)) {
            $actor_quests['quests'] = CanonicalRoomProjectionService::requireActorQuestDefaultsSnapshot(
              $id,
              $entity['actor_quest_defaults_snapshot'],
            );
            if (array_key_exists('starter_quests', $entity['actor_quest_defaults_snapshot'])) {
              $actor_quests['starter_quests'] = $entity['actor_quest_defaults_snapshot']['starter_quests'];
            }
            $snapshot_actor_quests[] = $actor_quests;
          }
          else {
            $actor_quests['quests'] = CanonicalRoomProjectionService::describeActorQuestDefaults($id);
            $starter_quests = CanonicalRoomProjectionService::describeActorQuestDefaults(CanonicalRoomProjectionService::canonicalizeStarterActorId($id));
            if ($actor_quests['quests'] === [] && $starter_quests !== []) {
              $actor_quests['starter_quests'] = $starter_quests;
            }
            $implicit_actor_quests[] = $actor_quests;
          }
        }
      }
    }
    ksort($rooms, SORT_STRING);
    ksort($definitions, SORT_STRING);
    foreach ($definitions as &$family_definitions) {
      ksort($family_definitions, SORT_STRING);
      $family_definitions = array_values($family_definitions);
    }
    unset($family_definitions);

    return [
      'schema_version' => 'storyline-dungeon-manifest-v1',
      'dungeon_id' => $dungeon_id,
      'version_id' => $version_id,
      'payload_hash' => (string) $published['version_row']['payload_hash'],
      'connector_rows_hash' => $this->hash($connector_rows),
      'rooms_by_placement' => $rooms,
      'placed_definitions' => $definitions,
      'unresolved_implicit_actor_quests' => $implicit_actor_quests,
      'snapshot_actor_quest_defaults' => $snapshot_actor_quests,
      'unresolved_item_quest_associations' => $item_quest_associations,
    ];
  }

  /**
   * Builds a conflict-checked set of pinned dungeon manifests.
   *
   * @param array<int, array{dungeon_id:string, version_id:string}> $pins
   *   Exact dungeon version references.
   */
  public function describeSet(array $pins): array {
    if (!array_is_list($pins)) {
      throw new \InvalidArgumentException('storyline_dungeon_manifest_pins_invalid');
    }
    $dungeons = [];
    $room_pins = [];
    $definition_pins = [];
    foreach ($pins as $pin) {
      if (!is_array($pin) || !is_string($pin['dungeon_id'] ?? NULL) || $pin['dungeon_id'] === ''
        || !is_string($pin['version_id'] ?? NULL) || $pin['version_id'] === '') {
        throw new \InvalidArgumentException('storyline_dungeon_manifest_pin_invalid');
      }
      $dungeon_id = $pin['dungeon_id'];
      if (isset($dungeons[$dungeon_id])) {
        if ($dungeons[$dungeon_id]['version_id'] !== $pin['version_id']) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_version_conflict:' . $dungeon_id);
        }
        continue;
      }
      $manifest = $this->describe($dungeon_id, $pin['version_id']);
      foreach ($manifest['rooms_by_placement'] as $room) {
        $id = $room['room_id'];
        $room_pin = ['version_id' => $room['version_id'], 'payload_hash' => $room['payload_hash']];
        if (isset($room_pins[$id]) && $room_pins[$id] !== $room_pin) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_room_conflict:' . $id);
        }
        $room_pins[$id] = $room_pin;
      }
      foreach ($manifest['placed_definitions'] as $family => $definitions) {
        foreach ($definitions as $definition) {
          $id = $definition['definition_id'];
          if (isset($definition_pins[$family][$id]) && $definition_pins[$family][$id] !== $definition) {
            throw new \UnexpectedValueException('storyline_dungeon_manifest_definition_conflict:' . $family . ':' . $id);
          }
          $definition_pins[$family][$id] = $definition;
        }
      }
      $dungeons[$dungeon_id] = $manifest;
    }
    ksort($dungeons, SORT_STRING);
    return [
      'schema_version' => 'storyline-dungeon-set-manifest-v1',
      'dungeons' => array_values($dungeons),
    ];
  }

  /**
   * Rejects direct definitions that disagree with pinned room placements.
   *
   * @param array<int, array<string, mixed>> $snapshots
   *   Exact direct placeable-definition snapshots from the definition authority.
   */
  public function assertDirectDefinitionCompatibility(array $set_manifest, array $snapshots): void {
    if (($set_manifest['schema_version'] ?? NULL) !== 'storyline-dungeon-set-manifest-v1'
      || !is_array($set_manifest['dungeons'] ?? NULL) || !array_is_list($set_manifest['dungeons'])
      || !array_is_list($snapshots)) {
      throw new \InvalidArgumentException('storyline_dungeon_manifest_comparison_invalid');
    }
    $direct = [];
    foreach ($snapshots as $snapshot) {
      $family = is_array($snapshot) ? (string) ($snapshot['family'] ?? '') : '';
      $id = is_array($snapshot) ? (string) ($snapshot['definition_id'] ?? '') : '';
      $version = is_array($snapshot) ? (string) ($snapshot['definition_version'] ?? '') : '';
      if (!is_array($snapshot) || !in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)
        || $id === '' || $version === '' || !CanonicalDefinitionService::placementSnapshotMatches($snapshot, $family, $id, $version)) {
        throw new \UnexpectedValueException('storyline_direct_definition_snapshot_invalid:' . $family . ':' . $id);
      }
      $pin = ['version' => $version, 'snapshot_hash' => $this->hash($snapshot)];
      if (isset($direct[$family][$id]) && $direct[$family][$id] !== $pin) {
        throw new \UnexpectedValueException('storyline_direct_definition_conflict:' . $family . ':' . $id);
      }
      $direct[$family][$id] = $pin;
    }
    foreach ($set_manifest['dungeons'] as $dungeon) {
      if (!is_array($dungeon) || !is_array($dungeon['placed_definitions'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_dungeon_manifest_comparison_invalid');
      }
      foreach ($dungeon['placed_definitions'] as $family => $definitions) {
        if (!is_array($definitions) || !array_is_list($definitions)) {
          throw new \UnexpectedValueException('storyline_dungeon_manifest_comparison_invalid');
        }
        foreach ($definitions as $definition) {
          if (!in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)
            || !is_array($definition) || ($definition['family'] ?? NULL) !== $family
            || !is_string($definition['definition_id'] ?? NULL)
            || $definition['definition_id'] === ''
            || !is_string($definition['version'] ?? NULL)
            || $definition['version'] === ''
            || !is_string($definition['snapshot_hash'] ?? NULL)
            || preg_match('/^[a-f0-9]{64}$/', $definition['snapshot_hash']) !== 1) {
            throw new \UnexpectedValueException('storyline_dungeon_manifest_comparison_invalid');
          }
          $id = $definition['definition_id'];
          if (isset($direct[$family][$id]) && $direct[$family][$id] !== [
            'version' => $definition['version'],
            'snapshot_hash' => $definition['snapshot_hash'],
          ]) {
            throw new \UnexpectedValueException('storyline_direct_definition_site_conflict:' . $family . ':' . $id);
          }
        }
      }
    }
  }

  private function hash(array $value): string {
    return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
  }

}
