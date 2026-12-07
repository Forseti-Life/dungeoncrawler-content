<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Actor;

use Drupal\Core\Database\Connection;

/**
 * Resolves a canonical actor to its unique campaign instance.
 */
final class CampaignActorIdentityResolver {

  public function __construct(private readonly Connection $database) {}

  public static function preserveRuntimeIdentity(array $current, array $incoming): array {
    foreach (['content_id', 'source_canonical_actor_id', '_spawn', '_campaign_identity'] as $key) {
      if (array_key_exists($key, $incoming)
        && (!array_key_exists($key, $current) || $incoming[$key] !== $current[$key])) {
        throw new \DomainException('campaign_actor_identity_change_forbidden:' . $key);
      }
      if (array_key_exists($key, $current)) {
        $incoming[$key] = $current[$key];
      }
    }
    return $incoming;
  }

  public function lockCampaign(int $campaign_id): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('campaign_actor_identity_transaction_required');
    }
    $exists = $this->database->select('dc_campaigns', 'c')->fields('c', ['id'])
      ->condition('id', $campaign_id)->forUpdate()->execute()->fetchField();
    if ($exists === FALSE) {
      throw new \UnexpectedValueException('campaign_actor_identity_campaign_missing:' . $campaign_id);
    }
  }

  public function loadSource(string $actor_id, bool $lock = FALSE, bool $npc_only = FALSE): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', 0)
      ->condition('instance_id', $actor_id)
      ->range(0, 2);
    if ($lock) {
      if (!$this->database->inTransaction()) {
        throw new \LogicException('storyline_actor_source_transaction_required');
      }
      $query->forUpdate();
    }
    $sources = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($sources) > 1) {
      throw new \UnexpectedValueException('storyline_actor_source_ambiguous:' . $actor_id);
    }
    if ($sources === []) {
      return [];
    }
    $source = $sources[0];
    if ($source['instance_id'] !== $actor_id) {
      throw new \UnexpectedValueException('storyline_actor_source_identity_mismatch:' . $actor_id);
    }
    if (!in_array($source['type'] ?? '', $npc_only ? ['npc'] : ['pc', 'npc'], TRUE)
      || (int) ($source['status'] ?? 0) === 2 || ($source['lifecycle_state'] ?? '') === 'archived') {
      throw new \RuntimeException(sprintf('Storyline actor %s is not an available canonical %s.', $actor_id, $npc_only ? 'NPC' : 'actor'));
    }
    return $source;
  }

  public function resolveReference(int $campaign_id, string $reference): ?array {
    if ($reference === '' || trim($reference) !== $reference) {
      throw new \InvalidArgumentException('campaign_actor_reference_invalid');
    }
    $rows = $this->database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', $campaign_id)->condition('instance_id', $reference)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) > 1 || ($rows !== [] && $rows[0]['instance_id'] !== $reference)) {
      throw new \UnexpectedValueException('campaign_actor_instance_ambiguous:' . $reference);
    }
    return $rows[0] ?? $this->findBySource($campaign_id, $reference);
  }

  public function findBySource(int $campaign_id, string $actor_id, bool $lock = FALSE): ?array {
    if ($lock && !$this->database->inTransaction()) {
      throw new \LogicException('campaign_actor_identity_transaction_required');
    }
    $source = $this->loadSource($actor_id, $lock);
    if ($source === []) {
      return NULL;
    }

    $source_query = $this->database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('type', $source['type'])
      ->condition('source_character_id', (int) $source['id']);
    if ($lock) {
      $source_query->forUpdate();
    }
    $rows = $source_query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($state)) {
        throw new \UnexpectedValueException('campaign_actor_identity_state_invalid:' . $row['instance_id']);
      }
      if (($state['_campaign_identity']['explicit_clone'] ?? FALSE) === TRUE) {
        continue;
      }
      $matches[(int) $row['id']] = $row;
    }
    if (count($matches) > 1) {
      throw new \UnexpectedValueException('storyline_actor_source_instance_ambiguous:' . $actor_id);
    }
    return $matches === [] ? NULL : reset($matches);
  }

  /**
   * Finds an unplaced instance in the district being materialized.
   *
   * Already placed instances are deliberately excluded: separate placements
   * of the same definition may represent different actors.
   */
  public function findUnplacedForPlacement(int $campaign_id, string $room_id, string $actor_id): ?array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('campaign_actor_identity_transaction_required');
    }
    $sources = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'instance_id'])
      ->condition('campaign_id', 0)
      ->condition('instance_id', $actor_id)
      ->range(0, 2)->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($sources) > 1 || ($sources !== [] && $sources[0]['instance_id'] !== $actor_id)) {
      throw new \UnexpectedValueException('campaign_actor_placement_source_ambiguous:' . $actor_id);
    }
    if ($sources === []) {
      return NULL;
    }
    $rows = $this->database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('source_character_id', (int) $sources[0]['id'])
      ->condition('type', 'npc')
      ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($state)) {
        throw new \UnexpectedValueException('campaign_actor_placement_state_invalid:' . $row['instance_id']);
      }
      if (array_key_exists('_spawn', $state)) {
        continue;
      }
      if (($state['_campaign_identity']['explicit_clone'] ?? FALSE) === TRUE) {
        continue;
      }
      $location = trim((string) ($row['location_ref'] ?? ''));
      if ($location !== '' && $location !== $room_id) {
        continue;
      }
      if ((int) ($row['status'] ?? 0) === 2 || ($row['lifecycle_state'] ?? '') === 'archived'
        || (int) ($row['is_active'] ?? 0) !== 1) {
        throw new \DomainException('campaign_actor_placement_inactive:' . $actor_id);
      }
      if (($state['content_id'] ?? $actor_id) !== $actor_id
        || ($state['source_canonical_actor_id'] ?? $actor_id) !== $actor_id) {
        throw new \UnexpectedValueException('campaign_actor_placement_source_conflict:' . $actor_id);
      }
      $matches[] = $row;
    }
    if (count($matches) > 1) {
      throw new \UnexpectedValueException('campaign_actor_placement_instance_ambiguous:' . $actor_id);
    }
    return $matches[0] ?? NULL;
  }

}
