<?php

namespace Drupal\dungeoncrawler_content\Service\RoomChat;

/**
 * Gathers room NPCs and their psychology profiles from runtime surfaces.
 */
final class RoomNpcProfileGatherer {

  /**
   * Selects a live NPC by runtime identity, or an unambiguous source identity.
   */
  public static function findTargetEntity(array $entities, string $reference): array {
    if ($reference === '') {
      return [];
    }
    $instances = [];
    $sources = [];
    foreach ($entities as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $instance = $entity['entity_instance_id'] ?? $entity['instance_id'] ?? NULL;
      $source = is_array($entity['entity_ref'] ?? NULL)
        ? ($entity['entity_ref']['content_id'] ?? NULL)
        : ($entity['entity_ref'] ?? NULL);
      if ($instance === $reference) {
        $instances[] = $entity;
      }
      if ($source === $reference) {
        $sources[] = $entity;
      }
    }
    $matches = $instances !== [] ? $instances : $sources;
    if (count($matches) > 1) {
      throw new \UnexpectedValueException('room_chat_actor_reference_ambiguous:' . $reference);
    }
    return $matches[0] ?? [];
  }

  /**
   * Gather all NPCs in the current room that have psychology profiles.
   *
   * @param callable(string):?array $load_profile
   * @param callable(array&,array&,array&,string,array,array):void $register_npc
   * @param callable():array $load_room_campaign_rows
   * @param callable(object,array):array $resolve_campaign_npc_profile
   * @param callable(string,array):void $log_info
   */
  public static function gather(
    int $campaign_id,
    string $room_id,
    array $dungeon_data,
    callable $load_profile,
    callable $register_npc,
    callable $load_room_campaign_rows,
    callable $resolve_campaign_npc_profile,
    callable $log_info
  ): array {
    $result = [];
    $seen_refs = [];
    $seen_names = [];

    foreach ($dungeon_data['entities'] ?? [] as $entity) {
      $ent_room = $entity['placement']['room_id'] ?? '';
      $ent_type = $entity['entity_type'] ?? $entity['entity_ref']['content_type'] ?? '';
      if ($ent_room !== $room_id || !in_array($ent_type, ['npc', 'creature'], TRUE)) {
        continue;
      }

      $ref = $entity['entity_instance_id'] ?? $entity['instance_id'] ?? $entity['entity_ref']['content_id'] ?? '';
      if (!$ref || isset($seen_refs[$ref])) {
        continue;
      }

      $profile = $load_profile($ref);
      if (!$profile) {
        continue;
      }

      $register_npc($result, $seen_refs, $seen_names, $ref, $entity, $profile);
    }

    foreach ($load_room_campaign_rows() as $row) {
      $resolved = $resolve_campaign_npc_profile($row, $seen_refs);
      if (empty($resolved['entity_ref']) || empty($resolved['profile'])) {
        continue;
      }
      $register_npc($result, $seen_refs, $seen_names, (string) $resolved['entity_ref'], [], $resolved['profile']);
    }

    return $result;
  }

}
