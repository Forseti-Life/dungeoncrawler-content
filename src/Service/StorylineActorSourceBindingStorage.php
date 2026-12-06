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
    $actor = $this->loadActor($character_id, TRUE);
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
    $binding = $this->find($character_id, TRUE);
    if ($binding === NULL
      || (int) $binding['campaign_character_id'] !== $character_id
      || $binding['actor_uuid'] !== $actor['uuid']
      || (int) $binding['campaign_id'] !== $campaign_id
      || $binding['instance_id'] !== $instance_id
      || $binding['actor_id'] !== $actor_id
      || (int) $binding['source_character_id'] !== $source_id
      || $binding['source_hash'] !== $hash) {
      throw new \UnexpectedValueException('storyline_actor_binding_write_invalid:' . $character_id);
    }
  }

  /**
   * Finds a binding, validating its durable runtime identity.
   *
   * A locking read acquires the actor first, matching binding creation.
   */
  public function find(int $character_id, bool $lock = FALSE): ?array {
    if ($lock && !$this->database->inTransaction()) {
      throw new \LogicException('storyline_actor_binding_transaction_required');
    }
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      return NULL;
    }
    $actor = $lock ? $this->loadActor($character_id, TRUE) : NULL;
    $query = $this->database->select(self::TABLE, 'b')->fields('b')
      ->condition('campaign_character_id', $character_id);
    if ($lock) {
      $query->forUpdate();
    }
    $binding = $query->execute()->fetchAssoc();
    if (!is_array($binding)) {
      return NULL;
    }
    $actor ??= $this->loadActor($character_id);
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
  public function isBoundOrMarked(int $character_id, ?string $state_data, bool $lock = FALSE): bool {
    if ($this->find($character_id, $lock) !== NULL) {
      return TRUE;
    }
    $state = self::decodeOptionalState($state_data, $character_id);
    return $state !== NULL && array_key_exists('storyline_actor_source_hash', $state);
  }

  /**
   * Blocks broad inventory access while any scoped actor input is uncomposed.
   */
  public function assertCampaignInventoryCompositionReady(?int $campaign_id, bool $lock = FALSE): void {
    if ($lock && !$this->database->inTransaction()) {
      throw new \LogicException('storyline_actor_runtime_guard_transaction_required');
    }
    $has_bindings = $this->database->schema()->tableExists(self::TABLE);
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'state_data']);
    if ($has_bindings) {
      $query->leftJoin(self::TABLE, 'b', 'b.campaign_character_id = c.id');
      $query->addField('b', 'campaign_character_id', 'bound_character_id');
    }
    if ($campaign_id !== NULL) {
      $query->condition('c.campaign_id', $campaign_id);
    }
    if ($lock) {
      $query->orderBy('c.id');
      $query->forUpdate();
    }
    foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      if (($row['bound_character_id'] ?? NULL) !== NULL) {
        $this->find((int) $row['id']);
        throw new \LogicException('storyline_actor_inventory_composition_unavailable:' . $row['id']);
      }
      $state = self::decodeOptionalState($row['state_data'], (int) $row['id']);
      if ($state !== NULL && array_key_exists('storyline_actor_source_hash', $state)) {
        throw new \LogicException('storyline_actor_inventory_composition_unavailable:' . $row['id']);
      }
    }
    if ($has_bindings) {
      $query = $this->database->select(self::TABLE, 'b')
        ->fields('b', ['campaign_character_id']);
      if ($campaign_id !== NULL) {
        $query->condition('campaign_id', $campaign_id);
      }
      $orphan = $query->range(0, 1)->execute()->fetchField();
      if ($orphan !== FALSE) {
        $this->find((int) $orphan);
        throw new \LogicException('storyline_actor_inventory_composition_unavailable:' . $orphan);
      }
    }
  }

  /**
   * Validates present actor state before checking for binding markers.
   */
  private static function decodeOptionalState(?string $encoded, int $character_id): ?array {
    if ($encoded === NULL || $encoded === '') {
      return NULL;
    }
    try {
      $object = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      $state = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_actor_inventory_state_invalid:' . $character_id, 0, $exception);
    }
    if (!$object instanceof \stdClass || !is_array($state)) {
      throw new \UnexpectedValueException('storyline_actor_inventory_state_invalid:' . $character_id);
    }
    return $state;
  }

  /**
   * Rejects attempts to supply a realization marker through raw writes.
   */
  public static function assertMarkerNotSupplied(mixed $state): void {
    if (is_string($state)) {
      try {
        $state = json_decode($state, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        throw new \UnexpectedValueException('storyline_actor_binding_marker_data_invalid', 0, $exception);
      }
    }
    if (is_object($state)) {
      $state = (array) $state;
    }
    if (is_array($state) && array_key_exists('storyline_actor_source_hash', $state)) {
      throw new \DomainException('storyline_actor_binding_marker_write_forbidden');
    }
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

  /**
   * Loads the actor identity, optionally as a locking read.
   */
  private function loadActor(int $character_id, bool $lock = FALSE): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['uuid', 'campaign_id', 'instance_id', 'source_character_id'])
      ->condition('id', $character_id);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \UnexpectedValueException('storyline_actor_binding_actor_missing:' . $character_id);
    }
    return $row;
  }

  private static function validUuid(mixed $uuid): bool {
    return is_string($uuid) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $uuid) === 1;
  }

}
