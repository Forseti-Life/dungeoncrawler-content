<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Owns reversible disassembly state for ordinary campaign items.
 */
final class DismantledItemService {

  public function __construct(
    private readonly Connection $database,
  ) {}

  public function dismantle(
    int $campaign_id,
    string $source_actor_id,
    string $item_instance_id,
    string $source_definition
  ): array {
    $row = $this->database->select(
      'dc_campaign_item_instances',
      'i'
    )->fields('i')
      ->condition('item_instance_id', $item_instance_id)
      ->condition('campaign_id', $campaign_id)
      ->forUpdate()
      ->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(
        'dismantle_item_not_found:' . $item_instance_id
      );
    }
    if (trim((string) ($row['location_ref'] ?? ''))
      !== $source_actor_id) {
      throw new \InvalidArgumentException(
        'Dismantle requires an object in the caster possession.'
      );
    }
    $state = json_decode(
      (string) ($row['state_data'] ?? '{}'),
      TRUE
    );
    $state = is_array($state) ? $state : [];
    if (!empty($state['dismantled'])) {
      throw new \RuntimeException(
        'dismantle_item_already_active:' . $item_instance_id
      );
    }
    if (($state['component_pieces'] ?? TRUE) === FALSE) {
      throw new \InvalidArgumentException(
        'Dismantle target lacks separable component pieces.'
      );
    }
    $bulk = $state['bulk']
      ?? $state['inventory_metadata']['bulk']
      ?? $state['definition']['bulk']
      ?? 'L';
    if (is_numeric($bulk) && (int) $bulk > 1) {
      throw new \InvalidArgumentException(
        'Dismantle supports Bulk 1 or less.'
      );
    }
    $state['dismantle_contract'] = [
      'schema_version' => 'dismantled-item-v1',
      'source_definition' => strtolower(trim($source_definition)),
      'source_actor_id' => $source_actor_id,
      'original' => [
        'broken' => !empty($state['broken']),
        'hidden' => !empty($state['hidden']),
        'visibility' => (string) (
          $state['visibility'] ?? 'visible'
        ),
        'conditions' => array_values((array) (
          $state['conditions'] ?? []
        )),
        'hit_points' => is_array($state['hit_points'] ?? NULL)
          ? $state['hit_points']
          : NULL,
      ],
    ];
    $state['dismantled'] = TRUE;
    $state['broken'] = TRUE;
    $state['hidden'] = TRUE;
    $state['visibility'] = 'hidden';
    $conditions = array_map(
      'strval',
      (array) ($state['conditions'] ?? [])
    );
    if (!in_array('broken', $conditions, TRUE)) {
      $conditions[] = 'broken';
    }
    $state['conditions'] = array_values(array_unique($conditions));
    $this->database->update('dc_campaign_item_instances')
      ->fields([
        'state_data' => json_encode(
          $state,
          JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ),
        'updated' => time(),
      ])
      ->condition('item_instance_id', $item_instance_id)
      ->execute();
    return [
      'item_instance_id' => $item_instance_id,
      'dismantled' => TRUE,
      'hidden' => TRUE,
      'broken' => TRUE,
    ];
  }

  public function restore(
    int $campaign_id,
    string $source_actor_id,
    string $source_definition
  ): array {
    $rows = $this->database->select(
      'dc_campaign_item_instances',
      'i'
    )->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->condition('location_ref', $source_actor_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $restored = [];
    foreach ($rows as $row) {
      $state = json_decode(
        (string) ($row['state_data'] ?? '{}'),
        TRUE
      );
      $contract = is_array($state['dismantle_contract'] ?? NULL)
        ? $state['dismantle_contract']
        : [];
      if (strtolower(trim((string) (
        $contract['source_definition'] ?? ''
      ))) !== strtolower(trim($source_definition))) {
        continue;
      }
      $original = is_array($contract['original'] ?? NULL)
        ? $contract['original']
        : [];
      $state['broken'] = !empty($original['broken']);
      $state['hidden'] = !empty($original['hidden']);
      $state['visibility'] = (string) (
        $original['visibility'] ?? 'visible'
      );
      $state['conditions'] = (array) (
        $original['conditions'] ?? []
      );
      if (is_array($original['hit_points'] ?? NULL)) {
        $state['hit_points'] = $original['hit_points'];
      }
      unset($state['dismantled'], $state['dismantle_contract']);
      $this->database->update('dc_campaign_item_instances')
        ->fields([
          'state_data' => json_encode(
            $state,
            JSON_UNESCAPED_UNICODE
              | JSON_UNESCAPED_SLASHES
              | JSON_THROW_ON_ERROR
          ),
          'updated' => time(),
        ])
        ->condition('item_instance_id', (string) $row['item_instance_id'])
        ->execute();
      $restored[] = (string) $row['item_instance_id'];
    }
    return [
      'restored_item_instance_ids' => $restored,
      'source_definition' => strtolower(trim($source_definition)),
    ];
  }

}
