<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Locks active map actors in a consistent order for hex mutations.
 */
final class CampaignActorLock {

  /**
   * Lock and return active room actors; the caller owns the transaction.
   */
  public static function acquire(Connection $database, int $campaign_id): array {
    if (!$database->inTransaction()) {
      throw new \LogicException('Campaign actor locks require a transaction.');
    }
    return $database->select('dc_campaign_characters', 'c')
      ->fields('c', [
        'id', 'instance_id', 'location_type', 'location_ref',
        'position_q', 'position_r', 'position_h3', 'position_world_id',
        'position_level_id', 'is_active',
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('is_active', 1)
      ->condition('location_type', 'room')
      ->orderBy('id')
      ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

}
