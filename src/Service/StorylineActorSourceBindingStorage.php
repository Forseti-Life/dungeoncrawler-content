<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores realization bindings separately from mutable actor state.
 *
 * A binding records a realization input; it is not publication attestation.
 */
final class StorylineActorSourceBindingStorage {

  public const TABLE = 'dc_storyline_actor_source_bindings';

  public function __construct(private readonly Connection $database) {}

  public function record(int $character_id, int $campaign_id, string $instance_id, string $actor_id, int $source_id, string $hash): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_actor_binding_transaction_required');
    }
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      throw new \RuntimeException('storyline_actor_binding_schema_missing');
    }
    $actor = $this->loadActor($character_id);
    if ($campaign_id <= 0 || $source_id <= 0 || $actor_id === '' || trim($actor_id) !== $actor_id
      || $instance_id === '' || trim($instance_id) !== $instance_id
      || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
      || (int) ($actor['campaign_id'] ?? 0) !== $campaign_id
      || ($actor['instance_id'] ?? NULL) !== $instance_id
      || (int) ($actor['source_character_id'] ?? 0) !== $source_id
      || !self::validUuid($actor['uuid'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_actor_binding_identity_invalid:' . $character_id);
    }
    $this->database->insert(self::TABLE)->fields([
      'campaign_character_id' => $character_id,
      'actor_uuid' => $actor['uuid'],
      'campaign_id' => $campaign_id,
      'instance_id' => $instance_id,
      'actor_id' => $actor_id,
      'source_character_id' => $source_id,
      'source_hash' => $hash,
    ])->execute();
  }

  /**
   * Finds a binding, validating its durable runtime identity.
   */
  public function find(int $character_id): ?array {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      return NULL;
    }
    $binding = $this->database->select(self::TABLE, 'b')->fields('b')
      ->condition('campaign_character_id', $character_id)->execute()->fetchAssoc();
    if (!is_array($binding)) {
      return NULL;
    }
    $actor = $this->loadActor($character_id);
    if (!self::validUuid($binding['actor_uuid'] ?? NULL)
      || (int) ($binding['campaign_id'] ?? 0) <= 0
      || (int) ($binding['source_character_id'] ?? 0) <= 0
      || ($actor['uuid'] ?? NULL) !== $binding['actor_uuid']
      || (int) ($actor['campaign_id'] ?? 0) !== (int) $binding['campaign_id']
      || ($actor['instance_id'] ?? NULL) !== $binding['instance_id']
      || (int) ($actor['source_character_id'] ?? 0) !== (int) $binding['source_character_id']
      || !is_string($binding['instance_id'] ?? NULL) || $binding['instance_id'] === ''
      || trim($binding['instance_id']) !== $binding['instance_id']
      || !is_string($binding['actor_id'] ?? NULL) || $binding['actor_id'] === ''
      || trim($binding['actor_id']) !== $binding['actor_id']
      || !is_string($binding['source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/', $binding['source_hash']) !== 1) {
      throw new \UnexpectedValueException('storyline_actor_binding_identity_invalid:' . $character_id);
    }
    return $binding;
  }

  /**
   * Whether replacing a row would discard a binding or an unverified marker.
   */
  public function isBoundOrMarked(int $character_id, ?string $state_data): bool {
    $state = json_decode((string) $state_data, TRUE);
    return $this->find($character_id) !== NULL
      || (is_array($state) && array_key_exists('storyline_actor_source_hash', $state));
  }

  /**
   * Validates current and incoming markers against the durable binding.
   */
  public function validateStateMarkers(int $runtime_id, array $current, array $incoming, string $reference): ?array {
    $current_hash = self::sourceHash($current, $reference);
    $incoming_hash = self::sourceHash($incoming, $reference);
    $binding = $this->find($runtime_id);
    $bound_hash = $binding['source_hash'] ?? NULL;
    if ($current_hash !== NULL && $current_hash !== $bound_hash) {
      throw new \UnexpectedValueException('storyline_actor_source_hash_unverified:' . $reference);
    }
    if ($incoming_hash !== NULL && $incoming_hash !== $bound_hash) {
      throw new \UnexpectedValueException('storyline_actor_source_hash_change_forbidden:' . $reference);
    }
    return $binding;
  }

  public static function sourceHash(array $state, string $reference): ?string {
    if (!array_key_exists('storyline_actor_source_hash', $state)) {
      return NULL;
    }
    $hash = $state['storyline_actor_source_hash'];
    if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_actor_source_hash_invalid:' . $reference);
    }
    return $hash;
  }

  private function loadActor(int $character_id): array {
    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['uuid', 'campaign_id', 'instance_id', 'source_character_id'])
      ->condition('id', $character_id)->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \UnexpectedValueException('storyline_actor_binding_actor_missing:' . $character_id);
    }
    return $row;
  }

  private static function validUuid(mixed $uuid): bool {
    return is_string($uuid) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $uuid) === 1;
  }

}
