<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Identifies the campaign-scoped manifest for a published district copy.
 */
final class ForestCaveDistrictSourceManifest {

  public static function id(int $campaign_id, string $canonical_source_id): string {
    if ($campaign_id <= 0 || trim($canonical_source_id) === '') {
      throw new \InvalidArgumentException('forest_cave_source_manifest_identity_invalid');
    }
    return 'fc-' . substr(hash('sha256', $campaign_id . ':' . $canonical_source_id), 0, 61);
  }

}
