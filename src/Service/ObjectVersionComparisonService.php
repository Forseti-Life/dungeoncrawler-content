<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;

/**
 * Compares stored object versions without changing either source.
 *
 * Lists are compared by position; this does not infer object identity or
 * select which changes should be applied to a campaign.
 */
final class ObjectVersionComparisonService {

  public function __construct(private readonly Connection $database) {}

  /**
   * Compares two stored actor versions.
   */
  public function compareActor(string $id, string $before_version, string $after_version): array {
    $storage = new CanonicalActorVersionStorage($this->database);
    return $this->compare(
      $storage->load($id, $before_version),
      $storage->load($id, $after_version),
      ['character_data', 'state_data', 'default_character_data', 'default_locations'],
    );
  }

  /**
   * Compares two stored item versions.
   */
  public function compareItem(string $id, string $before_version, string $after_version): array {
    $storage = new CanonicalItemVersionStorage($this->database);
    return $this->compare(
      $storage->load($id, $before_version),
      $storage->load($id, $after_version),
      ['tags', 'schema_data'],
    );
  }

  /**
   * Compares two published quest versions.
   */
  public function compareQuest(string $id, string $before_version, string $after_version): array {
    $storage = new CanonicalQuestTemplateService($this->database);
    return $this->compare(
      $storage->requirePublishedQuestTemplateRow($id, $before_version),
      $storage->requirePublishedQuestTemplateRow($id, $after_version),
      ['tags', 'prerequisites', 'objectives_schema', 'rewards_schema', 'story_impact'],
    );
  }

  /**
   * Compares two published storyline versions.
   */
  public function compareStoryline(string $id, string $before_version, string $after_version): array {
    $storage = new StorylinePublicationStorage($this->database);
    $before = $storage->loadVersion($id, $before_version, TRUE)['template_data'];
    $after = $storage->loadVersion($id, $after_version, TRUE)['template_data'];
    $changes = [];
    $this->compareValues($before, $after, '', $changes);
    return $changes;
  }

  /**
   * Compares a task and its objective rows within two storyline versions.
   */
  public function compareTask(string $storyline_id, string $task_id, string $before_version, string $after_version): array {
    $storage = new StorylinePublicationStorage($this->database);
    $before = $this->findStorylineTask($storage->loadVersion($storyline_id, $before_version, TRUE)['template_data'], $task_id);
    $after = $this->findStorylineTask($storage->loadVersion($storyline_id, $after_version, TRUE)['template_data'], $task_id);
    return $this->compareOptionalDocuments($before, $after, 'published_storyline_task_not_found:' . $storyline_id . ':' . $task_id);
  }

  /**
   * Finds the storyline-local task projection and its associated objectives.
   */
  private function findStorylineTask(\stdClass $storyline, string $task_id): ?\stdClass {
    $nodes = $storyline->questline->quest_nodes ?? [];
    $builder = $storyline->metadata->storyline_builder ?? [];
    $objectives = $builder->objectives ?? $builder->objective_completion_criteria ?? [];
    if (!is_array($nodes) || !is_array($objectives)) {
      throw new \UnexpectedValueException('published_storyline_tasks_invalid');
    }
    $task = NULL;
    foreach ($nodes as $node) {
      if (!$node instanceof \stdClass || !is_string($node->quest_id ?? NULL)) {
        throw new \UnexpectedValueException('published_storyline_task_invalid');
      }
      if ($node->quest_id === $task_id) {
        if ($task !== NULL) {
          throw new \UnexpectedValueException('published_storyline_task_duplicate:' . $task_id);
        }
        $task = $node;
      }
    }
    if ($task === NULL) {
      return NULL;
    }
    $task_objectives = [];
    foreach ($objectives as $objective) {
      if (!$objective instanceof \stdClass || !is_string($objective->task_id ?? NULL)) {
        throw new \UnexpectedValueException('published_storyline_objective_invalid');
      }
      if ($objective->task_id === $task_id) {
        $task_objectives[] = $objective;
      }
    }
    return (object) ['task' => $task, 'objectives' => $task_objectives];
  }

  /**
   * Compares a storyline's authored institution entry across its versions.
   */
  public function compareStorylineInstitution(string $storyline_id, string $institution_id, string $before_version, string $after_version): array {
    $storage = new StorylinePublicationStorage($this->database);
    $before = $this->findStorylineInstitution($storage->loadVersion($storyline_id, $before_version, TRUE)['template_data'], $institution_id);
    $after = $this->findStorylineInstitution($storage->loadVersion($storyline_id, $after_version, TRUE)['template_data'], $institution_id);
    return $this->compareOptionalDocuments($before, $after, 'published_storyline_institution_not_found:' . $storyline_id . ':' . $institution_id);
  }

  /**
   * Finds the authored institution entry, not its library definition.
   */
  private function findStorylineInstitution(\stdClass $storyline, string $institution_id): ?\stdClass {
    $institutions = $storyline->metadata->storyline_builder->institutions ?? [];
    if (!is_array($institutions)) {
      throw new \UnexpectedValueException('published_storyline_institutions_invalid');
    }
    $result = NULL;
    foreach ($institutions as $institution) {
      if (!$institution instanceof \stdClass || !is_string($institution->institution_id ?? NULL)) {
        throw new \UnexpectedValueException('published_storyline_institution_invalid');
      }
      if ($institution->institution_id === $institution_id) {
        if ($result !== NULL) {
          throw new \UnexpectedValueException('published_storyline_institution_duplicate:' . $institution_id);
        }
        $result = $institution;
      }
    }
    return $result;
  }

  /**
   * Compares two published room payloads, including their hexes.
   */
  public function compareRoom(string $id, string $before_version, string $after_version): array {
    $changes = [];
    $this->compareValues(
      $this->loadRoomDocument($id, $before_version),
      $this->loadRoomDocument($id, $after_version),
      '',
      $changes,
    );
    return $changes;
  }

  /**
   * Compares a room-local hex by its coordinates across room versions.
   */
  public function compareHex(string $room_id, string $before_version, string $after_version, int $q, int $r): array {
    $before = $this->findRoomHex($this->loadRoomDocument($room_id, $before_version), $q, $r);
    $after = $this->findRoomHex($this->loadRoomDocument($room_id, $after_version), $q, $r);
    return $this->compareOptionalDocuments($before, $after, 'published_room_hex_not_found:' . $room_id . ':' . $q . ':' . $r);
  }

  /**
   * Compares a placement within two published room versions.
   */
  public function comparePlacement(string $room_id, string $placement_id, string $before_version, string $after_version): array {
    $before = $this->findRoomPlacement($this->loadRoomDocument($room_id, $before_version), $placement_id);
    $after = $this->findRoomPlacement($this->loadRoomDocument($room_id, $after_version), $placement_id);
    return $this->compareOptionalDocuments($before, $after, 'published_room_placement_not_found:' . $room_id . ':' . $placement_id);
  }

  /**
   * Finds a placement by its room-local instance ID.
   */
  private function findRoomPlacement(\stdClass $room, string $placement_id): ?\stdClass {
    $placements = $room->placements ?? [];
    if (!is_array($placements)) {
      throw new \UnexpectedValueException('published_room_placements_invalid');
    }
    $result = NULL;
    foreach ($placements as $placement) {
      if (!$placement instanceof \stdClass || !is_string($placement->instance_id ?? NULL)) {
        throw new \UnexpectedValueException('published_room_placement_invalid');
      }
      if ($placement->instance_id === $placement_id) {
        if ($result !== NULL) {
          throw new \UnexpectedValueException('published_room_placement_duplicate:' . $placement_id);
        }
        $result = $placement;
      }
    }
    return $result;
  }

  /**
   * Compares a scoped object that may exist in only one version.
   */
  private function compareOptionalDocuments(?\stdClass $before, ?\stdClass $after, string $not_found): array {
    if ($before === NULL && $after === NULL) {
      throw new \OutOfBoundsException($not_found);
    }
    if ($before === NULL) {
      return [['type' => 'added', 'path' => '', 'after' => $after]];
    }
    if ($after === NULL) {
      return [['type' => 'removed', 'path' => '', 'before' => $before]];
    }
    $changes = [];
    $this->compareValues($before, $after, '', $changes);
    return $changes;
  }

  /**
   * Finds a local hex without treating list position as identity.
   */
  private function findRoomHex(\stdClass $room, int $q, int $r): ?\stdClass {
    if (!is_array($room->hexes ?? NULL)) {
      throw new \UnexpectedValueException('published_room_hexes_invalid');
    }
    $result = NULL;
    foreach ($room->hexes as $hex) {
      if (!$hex instanceof \stdClass || !is_int($hex->q ?? NULL) || !is_int($hex->r ?? NULL)) {
        throw new \UnexpectedValueException('published_room_hex_invalid');
      }
      if ($hex->q === $q && $hex->r === $r) {
        if ($result !== NULL) {
          throw new \UnexpectedValueException('published_room_hex_duplicate:' . $q . ':' . $r);
        }
        $result = $hex;
      }
    }
    return $result;
  }

  /**
   * Compares two published dungeon payloads.
   */
  public function compareDungeon(string $id, string $before_version, string $after_version): array {
    $changes = [];
    $this->compareValues(
      $this->loadDungeonDocument($id, $before_version),
      $this->loadDungeonDocument($id, $after_version),
      '',
      $changes,
    );
    return $changes;
  }

  /**
   * Reads a room through the existing publication decoder.
   */
  private function loadRoomDocument(string $id, string $version): \stdClass {
    $rows = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['version_id', 'room_id', 'published_at', 'room_payload', 'payload_hash'])
      ->condition('version_id', $version)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('published_room_version_not_found:' . $version);
    }
    if (count($rows) !== 1 || ($rows[0]['room_id'] ?? NULL) !== $id) {
      throw new \UnexpectedValueException('published_room_version_identity_invalid:' . $version);
    }
    RoomEditorService::decodePublishedRoomSource($version, $rows[0]);
    $document = json_decode($rows[0]['room_payload'], FALSE, 512, JSON_THROW_ON_ERROR);
    if (!$document instanceof \stdClass) {
      throw new \UnexpectedValueException('published_room_document_invalid:' . $version);
    }
    return $document;
  }

  /**
   * Reads a dungeon through the existing publication decoder.
   */
  private function loadDungeonDocument(string $id, string $version): \stdClass {
    $rows = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['version_id', 'dungeon_id', 'published_at', 'dungeon_payload', 'payload_hash'])
      ->condition('dungeon_id', $id)->condition('version_id', $version)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('published_dungeon_version_not_found:' . $id . ':' . $version);
    }
    if (count($rows) !== 1 || $rows[0]['dungeon_id'] !== $id || $rows[0]['version_id'] !== $version
      || (int) $rows[0]['published_at'] <= 0) {
      throw new \UnexpectedValueException('published_dungeon_version_identity_invalid:' . $version);
    }
    DungeonEditorService::decodePublishedDungeonPayload($id, $version, $rows[0]['dungeon_payload'], $rows[0]['payload_hash']);
    $document = json_decode($rows[0]['dungeon_payload'], FALSE, 512, JSON_THROW_ON_ERROR);
    if (!$document instanceof \stdClass) {
      throw new \UnexpectedValueException('published_dungeon_document_invalid:' . $version);
    }
    return $document;
  }

  /**
   * Compares source rows after decoding embedded JSON fields.
   */
  private function compare(array $before, array $after, array $json_fields): array {
    $before = $this->decodeFields($before, $json_fields);
    $after = $this->decodeFields($after, $json_fields);
    $changes = [];
    $this->compareValues((object) $before, (object) $after, '', $changes);
    return $changes;
  }

  /**
   * Decodes JSON fields while preserving object and list types.
   */
  private function decodeFields(array $source, array $json_fields): array {
    foreach ($json_fields as $field) {
      if (isset($source[$field]) && is_string($source[$field]) && $source[$field] !== '') {
        $source[$field] = json_decode($source[$field], FALSE, 512, JSON_THROW_ON_ERROR);
      }
    }
    return $source;
  }

  /**
   * Compares values recursively, recording changes at JSON-pointer paths.
   */
  private function compareValues(mixed $before, mixed $after, string $path, array &$changes): void {
    if ($before instanceof \stdClass && $after instanceof \stdClass) {
      $this->compareMembers(get_object_vars($before), get_object_vars($after), $path, $changes);
    }
    elseif (is_array($before) && is_array($after)) {
      $this->compareMembers($before, $after, $path, $changes);
    }
    elseif ($before !== $after) {
      $changes[] = ['type' => 'changed', 'path' => $path, 'before' => $before, 'after' => $after];
    }
  }

  /**
   * Compares the members of two objects or lists.
   */
  private function compareMembers(array $before, array $after, string $path, array &$changes): void {
    foreach ($before as $key => $value) {
      $child = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
      if (!array_key_exists($key, $after)) {
        $changes[] = ['type' => 'removed', 'path' => $child, 'before' => $value];
      }
      else {
        $this->compareValues($value, $after[$key], $child, $changes);
      }
    }
    foreach ($after as $key => $value) {
      if (!array_key_exists($key, $before)) {
        $child = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
        $changes[] = ['type' => 'added', 'path' => $child, 'after' => $value];
      }
    }
  }

}
