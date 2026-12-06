<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Persists campaign storyline instances with independent runtime revisions.
 */
final class CampaignStorylineStorage {

  public function __construct(private readonly Connection $database) {}

  /**
   * Inserts a new instance at its first campaign revision.
   */
  public function insert(array $fields): void {
    (new CampaignInstanceRevisionStorage($this->database, 'dc_campaign_storylines', 'updated_at'))->insert($fields);
  }

  /**
   * Updates an instance, advancing its revision only when its state changes.
   */
  public function update(int $campaign_id, string $storyline_id, array $fields): array {
    $result = (new CampaignInstanceRevisionStorage($this->database, 'dc_campaign_storylines', 'updated_at'))->update([
      'campaign_id' => $campaign_id,
      'storyline_id' => $storyline_id,
    ], $fields);
    if ($result === NULL) {
      throw new \OutOfBoundsException(sprintf('campaign_storyline_not_found:%d:%s', $campaign_id, $storyline_id));
    }
    return $result['row'];
  }

}
