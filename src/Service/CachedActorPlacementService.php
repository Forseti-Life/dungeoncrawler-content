<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Temporarily moves standard campaign actors out of ordinary placement.
 */
final class CachedActorPlacementService {

  public function __construct(
    private readonly Connection $database,
    private readonly CombatEncounterStore $encounters,
    private readonly ActorRuntimeStateStore $actorRuntime,
  ) {}

  public function cache(
    int $campaign_id,
    int $encounter_id,
    string $source_actor_id,
    string $target_actor_id,
    string $source_definition
  ): array {
    $target_actor_id = trim($target_actor_id);
    $source_actor_id = trim($source_actor_id);
    if ($campaign_id <= 0 || $target_actor_id === ''
      || $source_actor_id === '' || trim($source_definition) === '') {
      throw new \InvalidArgumentException(
        'Actor cache requires campaign, source, target, and source definition.'
      );
    }
    $row = $this->database->select(
      'dc_campaign_characters',
      'c'
    )->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $target_actor_id)
      ->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(
        'actor_cache_target_not_found:' . $target_actor_id
      );
    }
    $state = json_decode(
      (string) ($row['state_data'] ?? '{}'),
      TRUE
    );
    $state = is_array($state) ? $state : [];
    if (!empty($state['cached_actor_placement'])) {
      throw new \RuntimeException(
        'actor_cache_already_active:' . $target_actor_id
      );
    }
    $runtime_entities = $this->actorRuntime->loadActorEntities(
      $campaign_id
    );
    $runtime_payload = NULL;
    foreach ($runtime_entities as $entity) {
      if (trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? ''
      )) === $target_actor_id) {
        $runtime_payload = $entity;
        break;
      }
    }
    $state['cached_actor_placement'] = [
      'schema_version' => 'cached-actor-placement-v1',
      'source_definition' => strtolower(trim($source_definition)),
      'source_actor_id' => $source_actor_id,
      'target_actor_id' => $target_actor_id,
      'original' => [
        'position_q' => (int) ($row['position_q'] ?? 0),
        'position_r' => (int) ($row['position_r'] ?? 0),
        'position_h3' => (string) ($row['position_h3'] ?? ''),
        'last_room_id' => (string) ($row['last_room_id'] ?? ''),
        'location_type' => (string) ($row['location_type'] ?? ''),
        'location_ref' => (string) ($row['location_ref'] ?? ''),
        'is_active' => (int) ($row['is_active'] ?? 1),
      ],
      'runtime_payload' => $runtime_payload,
    ];
    $now = time();
    $transaction = $this->database->startTransaction();
    try {
      $this->database->update('dc_campaign_characters')
        ->fields([
          'state_data' => json_encode(
            $state,
            JSON_UNESCAPED_UNICODE
              | JSON_UNESCAPED_SLASHES
              | JSON_THROW_ON_ERROR
          ),
          'location_type' => 'cached_actor',
          'location_ref' => $source_actor_id,
          'is_active' => 0,
          'updated' => $now,
          'changed' => $now,
        ])
        ->condition('id', (int) $row['id'])
        ->execute();
      if ($encounter_id > 0) {
        $encounter = $this->encounters->loadEncounter($encounter_id);
        foreach ((array) ($encounter['participants'] ?? []) as $participant) {
          if ((string) ($participant['entity_id'] ?? '')
            !== $target_actor_id) {
            continue;
          }
          $entity_ref = json_decode(
            (string) ($participant['entity_ref'] ?? '{}'),
            TRUE
          );
          $entity_ref = is_array($entity_ref) ? $entity_ref : [];
          $entity_ref['cached_actor_placement'] = [
            'source_definition' => strtolower(trim($source_definition)),
            'source_actor_id' => $source_actor_id,
          ];
          $this->encounters->updateParticipant(
            (int) $participant['id'],
            [
              'status' => 'cached_actor',
              'entity_ref' => $entity_ref,
            ]
          );
        }
      }
      if ($this->database->schema()->tableExists(
        'dc_campaign_actor_runtime_state'
      )) {
        $this->database->delete(
          'dc_campaign_actor_runtime_state'
        )->condition('campaign_id', $campaign_id)
          ->condition('actor_instance_id', $target_actor_id)
          ->execute();
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $exception;
    }
    return [
      'target_actor_id' => $target_actor_id,
      'source_actor_id' => $source_actor_id,
      'source_definition' => strtolower(trim($source_definition)),
      'cached' => TRUE,
    ];
  }

  public function restore(
    int $campaign_id,
    int $encounter_id,
    string $source_actor_id,
    string $source_definition
  ): array {
    $rows = $this->database->select(
      'dc_campaign_characters',
      'c'
    )->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', 'cached_actor')
      ->condition('location_ref', $source_actor_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $restored = [];
    $transaction = $this->database->startTransaction();
    try {
      foreach ($rows as $row) {
        $state = json_decode(
          (string) ($row['state_data'] ?? '{}'),
          TRUE
        );
        $cache = is_array($state['cached_actor_placement'] ?? NULL)
          ? $state['cached_actor_placement']
          : [];
        if (strtolower(trim((string) (
          $cache['source_definition'] ?? ''
        ))) !== strtolower(trim($source_definition))) {
          continue;
        }
        $original = is_array($cache['original'] ?? NULL)
          ? $cache['original']
          : [];
        $target_actor_id = (string) ($row['instance_id'] ?? '');
        unset($state['cached_actor_placement']);
        $this->database->update('dc_campaign_characters')
          ->fields([
            'state_data' => json_encode(
              $state,
              JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            ),
            'position_q' => (int) ($original['position_q'] ?? 0),
            'position_r' => (int) ($original['position_r'] ?? 0),
            'position_h3' => (string) ($original['position_h3'] ?? ''),
            'last_room_id' => (string) ($original['last_room_id'] ?? ''),
            'location_type' => (string) (
              $original['location_type'] ?? 'room'
            ),
            'location_ref' => (string) (
              $original['location_ref'] ?? ''
            ),
            'is_active' => (int) ($original['is_active'] ?? 1),
            'updated' => time(),
            'changed' => time(),
          ])
          ->condition('id', (int) $row['id'])
          ->execute();
        if (is_array($cache['runtime_payload'] ?? NULL)) {
          $this->actorRuntime->syncFromEntities(
            $campaign_id,
            [$cache['runtime_payload']]
          );
        }
        if ($encounter_id > 0) {
          $encounter = $this->encounters->loadEncounter($encounter_id);
          foreach ((array) ($encounter['participants'] ?? []) as $participant) {
            if ((string) ($participant['entity_id'] ?? '')
              !== $target_actor_id) {
              continue;
            }
            $entity_ref = json_decode(
              (string) ($participant['entity_ref'] ?? '{}'),
              TRUE
            );
            $entity_ref = is_array($entity_ref) ? $entity_ref : [];
            unset($entity_ref['cached_actor_placement']);
            $this->encounters->updateParticipant(
              (int) $participant['id'],
              [
                'status' => 'active',
                'entity_ref' => $entity_ref,
                'position_q' => (int) ($original['position_q'] ?? 0),
                'position_r' => (int) ($original['position_r'] ?? 0),
              ]
            );
          }
        }
        $restored[] = $target_actor_id;
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $exception;
    }
    return [
      'source_actor_id' => $source_actor_id,
      'source_definition' => strtolower(trim($source_definition)),
      'restored_actor_ids' => $restored,
    ];
  }

}
