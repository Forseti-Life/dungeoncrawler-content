<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Commands;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalActorCoverageService;
use Drush\Commands\DrushCommands;

/**
 * Operator command for forward canonical actor catalog enrichment.
 */
final class CanonicalActorCoverageCommands extends DrushCommands {

  public function __construct(
    private readonly CanonicalActorCoverageService $coverage,
  ) {
    parent::__construct();
  }

  /**
   * Ensure one profile/level has a canonical actor and portrait.
   *
   * @command dungeoncrawler_content:canonical-actor-coverage
   * @option profile Canonical district profile.
   * @option level Target actor level.
   * @option owner Owner uid for generated media.
   * @option rarity Canonical rarity. Defaults to common.
   * @aliases dc:canonical-actor-coverage
   */
  public function ensure(array $options = [
    'profile' => 'forest',
    'level' => 1,
    'owner' => 1,
    'rarity' => 'common',
  ]): int {
    $profile = trim((string) ($options['profile'] ?? ''));
    $level = (int) ($options['level'] ?? 0);
    $owner = (int) ($options['owner'] ?? 0);
    $rarity = trim((string) ($options['rarity'] ?? 'common'));
    if ($profile === '' || $level < -1 || $owner <= 0 || $rarity === '') {
      throw new \InvalidArgumentException('canonical_actor_coverage_options_invalid');
    }
    $result = $this->coverage->ensure([
      'profile_id' => $profile,
      'class' => 'creature',
      'level' => $level,
      'rarity' => $rarity,
      'prompt' => sprintf(
        'Create an original level %d creature for a %s district. Include a complete executable stat block, a nonempty description, hex_footprint exactly 1, and spawn.encounter_themes containing "%s". Do not reference third-party setting characters.',
        $level,
        $profile,
        $profile,
      ),
      'seed' => sprintf('%u', crc32($profile . ':' . $level . ':' . $rarity)) % 2147483647,
    ], $owner);
    $this->io()->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    return self::EXIT_SUCCESS;
  }

}
