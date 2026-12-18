<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Resolves canonical image storage targets without depending on image services.
 */
final class ObjectImageTargetResolver {

  public const TARGET_TYPES = ['room', 'dungeon', 'actor', 'item', 'obstacle', 'trap', 'hazard', 'terrain', 'institution', 'storyline'];

  public function __construct(
    private readonly Connection $database,
    private readonly ?InstitutionLibraryService $institutions = NULL,
  ) {}

  /**
   * @return array{string,string,string,string}
   */
  public function resolve(string $type, string $object_id, array $payload = []): array {
    $type = strtolower(trim($type));
    $object_id = trim($object_id);
    if (!in_array($type, self::TARGET_TYPES, TRUE) || $object_id === '') {
      throw new \InvalidArgumentException('object_image_target_invalid');
    }
    if (in_array($type, ['item', 'obstacle', 'trap', 'hazard'], TRUE)) {
      $payload = $payload !== [] ? $payload : $this->definitionPayload($type, $object_id);
      return self::deterministicTarget($type, $object_id, $payload);
    }
    if ($type === 'actor') {
      return $this->actorTarget($object_id);
    }
    if ($type === 'institution') {
      if ($this->institutions === NULL) {
        throw new \LogicException('institution_image_library_unavailable');
      }
      return self::institutionTarget($this->institutions, $object_id);
    }
    if ($type === 'storyline') {
      $exists = $this->database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
        ->fields('d', ['draft_id'])
        ->condition('draft_id', $object_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($exists === FALSE || $exists === NULL || $exists === '') {
        throw new \OutOfBoundsException('storyline_image_target_missing');
      }
      return self::deterministicTarget($type, $object_id);
    }
    return self::deterministicTarget($type, $object_id);
  }

  /**
   * @return array{string,string,string,string}
   */
  private function definitionPayload(string $family, string $definition_id): array {
    $content_type = $family === 'obstacle' ? 'obstacle_object' : $family;
    $encoded = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['schema_data'])
      ->condition('content_type', $content_type)
      ->condition('content_id', $definition_id)
      ->execute()
      ->fetchField();
    if ($encoded === FALSE || $encoded === NULL) {
      throw new \OutOfBoundsException('definition_missing:' . $family . ':' . $definition_id);
    }
    $payload = json_decode((string) $encoded, TRUE);
    if (!is_array($payload)) {
      throw new \UnexpectedValueException('definition_payload_invalid:' . $family . ':' . $definition_id);
    }
    return $payload;
  }

  /**
   * @return array{string,string,string,string}
   */
  private function actorTarget(string $actor_id): array {
    return self::actorPortraitTarget($this->database, $actor_id);
  }

  /**
   * The one actor portrait link lookup shared by image callers.
   *
   * @return array{string,string,string,string}
   */
  public static function actorPortraitTarget(Connection $database, string $actor_id): array {
    $library_id = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', 0)
      ->condition('instance_id', $actor_id)
      ->condition('lifecycle_state', 'canonical_template')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($library_id !== FALSE && $library_id !== NULL && $library_id !== '') {
      return ['dc_campaign_characters', (string) $library_id, 'portrait', 'original'];
    }
    $canonical_id = $database->select('dc_canonical_actors', 'a')
      ->fields('a', ['actor_id'])
      ->condition('actor_id', $actor_id)
      ->condition('actor_type', CanonicalDefinitionService::LIBRARY_ACTOR_TYPES, 'NOT IN')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($canonical_id !== FALSE && $canonical_id !== NULL && $canonical_id !== '') {
      return ['dc_canonical_actors', $actor_id, 'portrait', 'original'];
    }
    throw new \OutOfBoundsException('definition_missing:actor:' . $actor_id);
  }

  /**
   * @return array{string,string,string,string}
   */
  public static function deterministicTarget(string $type, string $object_id, array $payload = []): array {
    $type = strtolower(trim($type));
    $object_id = trim($object_id);
    if ($object_id === '') {
      throw new \InvalidArgumentException('object_image_target_invalid');
    }
    if ($type === 'room') {
      return ['dungeoncrawler_content_rooms', $object_id, 'room_view', 'establishing'];
    }
    if ($type === 'dungeon') {
      return ['dungeoncrawler_content_dungeons', $object_id, 'preview', 'original'];
    }
    if ($type === 'actor') {
      return ['dc_canonical_actors', $object_id, 'portrait', 'original'];
    }
    if (in_array($type, ['item', 'obstacle', 'trap', 'hazard'], TRUE)) {
      $existing = trim((string) ($payload['visual']['sprite_id'] ?? ''));
      $sprite_id = $existing !== '' && !str_starts_with($existing, 'generic_')
        ? $existing
        : CanonicalDefinitionService::defaultSpriteId($type, $object_id);
      return ['dc_dungeon_sprites', $sprite_id, 'sprite', 'original'];
    }
    if ($type === 'terrain') {
      return ['dungeoncrawler_content_terrain_images', $object_id, 'tile', 'original'];
    }
    if ($type === 'storyline') {
      return ['dungeoncrawler_content_storyline_authoring_drafts', $object_id, 'cover', 'original'];
    }
    throw new \InvalidArgumentException('object_image_target_invalid');
  }

  /**
   * @return array{string,string,string,string}
   */
  public static function institutionTarget(InstitutionLibraryService $institutions, string $object_id): array {
    $object_id = trim($object_id);
    if ($object_id === '') {
      throw new \InvalidArgumentException('object_image_target_invalid');
    }
    $reference = $institutions->loadByReference($object_id);
    $slug = is_array($reference) ? trim((string) ($reference['canonicalSlug'] ?? '')) : '';
    $row = $slug !== '' ? $institutions->loadRow($slug) : NULL;
    if (!is_array($row) || (int) ($row['id'] ?? 0) < 1) {
      throw new \OutOfBoundsException('institution_image_target_missing');
    }
    return [InstitutionLibraryService::TABLE, (string) $row['id'], 'emblem', 'original'];
  }

}
